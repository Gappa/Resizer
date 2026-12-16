<?php
declare(strict_types=1);

namespace Nelson\Resizer\Tests;

use Exception;
use Latte\Engine;
use Latte\Loaders\StringLoader;
use Nelson\Resizer\Access\AccessDecision;
use Nelson\Resizer\Access\AccessGuard;
use Nelson\Resizer\DI\ResizerConfigDTO;
use Nelson\Resizer\Latte\ResizerExtension;
use Nelson\Resizer\OutputFormat;
use Nelson\Resizer\Resizer;
use Nelson\Resizer\ResizerConfig;
use Nelson\Resizer\ResizerLinkGenerator;
use Nelson\Resizer\Placeholder\PlaceholderGenerator;
use Nelson\Resizer\UrlSigner;
use Nette\Application\LinkGenerator;
use Nette\Application\PresenterFactory;
use Nette\Application\Routers\RouteList;
use Nette\Application\UI\Control;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Nette\Utils\FileSystem;
use PHPUnit\Framework\TestCase;

class ResizerLinkGeneratorTest extends TestCase
{
	private const IMAGE = 'fixtures/test.png';
	private const PUBLIC_DIR = __DIR__ . '/_public/ir';


	protected function tearDown(): void
	{
		parent::tearDown();
		FileSystem::delete(__DIR__ . '/_public');
	}


	public function testPublicCacheDirOutsideWwwDir(): void
	{
		$this->expectException(Exception::class);
		$this->getConfig(__DIR__ . '/../temp/ir');
	}


	public function testPublicCacheUrlPath(): void
	{
		$config = $this->getConfig(self::PUBLIC_DIR);
		$this->assertTrue($config->isStatic());
		$this->assertSame('_public/ir/', $config->getPublicCacheUrlPath());
		$this->assertSame(FileSystem::normalizePath(self::PUBLIC_DIR) . '/', $config->getPublicCacheDir());
	}


	public function testDisabled(): void
	{
		[$generator, $resizer] = $this->create(null);
		$resizer->process(self::IMAGE, 'c100xc100');

		$this->assertFalse($generator->isStatic());
		$this->assertNull($generator->getStaticUrl(self::IMAGE, 'c100xc100'));
		$this->assertNull($generator->resolveFormat(self::IMAGE));
	}


	public function testStaticUrlAfterProcessing(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, webp: true);

		$this->assertNull($generator->getStaticUrl(self::IMAGE, 'c100xc100'));

		// the browser does not accept WEBP, but the format resolved for the link is used
		$format = $generator->resolveFormat(self::IMAGE);
		$this->assertSame('webp', $format);

		$thumbnail = $resizer->process(self::IMAGE, 'c100xc100', $format);
		$this->assertSame(
			FileSystem::normalizePath(self::PUBLIC_DIR . '/fixtures/test.png/c100xc100.webp'),
			FileSystem::normalizePath($thumbnail),
		);

		$this->assertSame(
			'/web/_public/ir/fixtures/test.png/c100xc100.webp',
			$generator->getStaticUrl(self::IMAGE, 'c100xc100'),
		);

		$this->assertSame(
			'https://example.com/web/_public/ir/fixtures/test.png/c100xc100.webp',
			$generator->getStaticUrl(self::IMAGE, 'c100xc100', absolute: true),
		);

		// a different format has not been generated yet
		$this->assertNull($generator->getStaticUrl(self::IMAGE, 'c100xc100', 'png'));
	}


	public function testProtectedImageIsNotInPublicCache(): void
	{
		$guard = new AccessGuard([new FakeAccessPolicy('fixtures/', AccessDecision::allow())]);
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, accessGuard: $guard);
		$protectedCache = __DIR__ . '/../temp/resizer/fixtures/test.png';

		try {
			$thumbnail = $resizer->process(self::IMAGE, 'c100xc100', 'png');

			// the web server would serve a thumbnail in the public cache to anyone
			$this->assertSame(
				FileSystem::normalizePath($protectedCache . '/c100xc100.png'),
				FileSystem::normalizePath($thumbnail),
			);
			$this->assertDirectoryDoesNotExist(self::PUBLIC_DIR . '/fixtures');

			// links go to the resize presenter, which checks the access
			$this->assertNull($generator->getStaticUrl(self::IMAGE, 'c100xc100', 'png'));
			$this->assertSame('/ir/c100xc100/fixtures/test.png?format=png', $generator->link($this->createLinkStub(), self::IMAGE, 'c100xc100', 'png'));

			// the tiny thumbnail of a placeholder too
			$generator->getPlaceholderStyle(self::IMAGE, 'c100xc100');
			$this->assertNotEmpty(glob($protectedCache . '/*-q40.*'));
			$this->assertDirectoryDoesNotExist(self::PUBLIC_DIR . '/fixtures');
		} finally {
			FileSystem::delete($protectedCache);
		}
	}


	public function testPublicImageWithPolicies(): void
	{
		$guard = new AccessGuard([new FakeAccessPolicy('storage/', AccessDecision::deny())]);
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, accessGuard: $guard);
		$resizer->process(self::IMAGE, 'c100xc100', 'png');

		$this->assertSame('/web/_public/ir/fixtures/test.png/c100xc100.png', $generator->getStaticUrl(self::IMAGE, 'c100xc100', 'png'));
	}


	public function testAutoParams(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR);
		$resizer->process(self::IMAGE, 'auto', 'png');

		$this->assertSame('/web/_public/ir/fixtures/test.png/auto.png', $generator->getStaticUrl(self::IMAGE));
	}


	public function testUrlEncoding(): void
	{
		[$generator] = $this->create(self::PUBLIC_DIR);

		$thumbnail = self::PUBLIC_DIR . '/dir with space/ž.png/x100.png';
		FileSystem::write($thumbnail, 'data');

		$this->assertSame(
			'/web/_public/ir/dir%20with%20space/%C5%BE.png/x100.png',
			$generator->getStaticUrl('/dir with space/ž.png', 'x100'),
		);
	}


	public function testInvalidInput(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR);
		$resizer->process(self::IMAGE, 'c100xc100', 'png');

		$this->assertNull($generator->getStaticUrl(self::IMAGE, 'nonsense'));
		$this->assertNull($generator->getStaticUrl('fixtures/../fixtures/test.png', 'c100xc100'));
		$this->assertNull($generator->getStaticUrl(self::IMAGE, 'c100xc100', 'exe'));
		$this->assertNull($generator->getStaticUrl('', 'c100xc100'));
	}


	public function testEmptyThumbnailIsIgnored(): void
	{
		[$generator] = $this->create(self::PUBLIC_DIR);
		FileSystem::write(self::PUBLIC_DIR . '/fixtures/test.png/c100xc100.png', '');

		$this->assertNull($generator->getStaticUrl(self::IMAGE, 'c100xc100'));
	}


	public function testLinkForPhpCode(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, webp: true);

		$control = $this->createMock(Control::class);
		$control->expects($this->exactly(2))
			->method('link')
			->willReturnCallback(fn(string $destination, array $args): string => $destination . ' ' . json_encode($args, JSON_THROW_ON_ERROR));

		$this->assertSame(
			':Resizer:Resize: ["fixtures\/test.png","c100xc100","webp"]',
			$generator->link($control, self::IMAGE, 'c100xc100'),
		);
		$this->assertSame(
			'//:Resizer:Resize: ["fixtures\/test.png","c100xc100","png"]',
			$generator->link($control, self::IMAGE, 'c100xc100', 'png', absolute: true),
		);

		$resizer->process(self::IMAGE, 'c100xc100', 'webp');

		$this->assertSame(
			'/web/_public/ir/fixtures/test.png/c100xc100.webp',
			$generator->link($control, self::IMAGE, 'c100xc100'),
		);
	}


	public function testRewriteHtml(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, webp: true);
		$resizer->process(self::IMAGE, '200x100!', 'webp');

		$html = '<p>Text /web/ir/x/y.png and /web/ir/300x/fixtures/test.png</p>'
			. '<img src="/web/ir/200x100!/fixtures/test.png" alt="">'
			. "<img src='https://example.com/web/ir/200x100!/fixtures/test.png'>"
			. '<img src="/web/ir/300x/fixtures/test.png">'
			. '<img src="/web/ir/300x/fixtures/test.png?format=png">'
			. '<img src="/web/ir/300x/fixtures/test.png?foo=1">'
			. '<img src="https://other.com/web/ir/200x100!/fixtures/test.png">'
			. '<img srcset="/web/ir/200x100!/fixtures/test.png 1x, /web/ir/400x/fixtures/test.png 2x">'
			. '<a href="/web/ir/200x100!/fixtures/test.png?format=webp">x</a>';

		$this->assertSame(
			'<p>Text /web/ir/x/y.png and /web/ir/300x/fixtures/test.png</p>'
			. '<img src="/web/_public/ir/fixtures/test.png/200x100%21.webp" alt="">'
			. "<img src='https://example.com/web/_public/ir/fixtures/test.png/200x100%21.webp'>"
			. '<img src="/web/ir/300x/fixtures/test.png?format=webp">'
			. '<img src="/web/ir/300x/fixtures/test.png?format=png">'
			. '<img src="/web/ir/300x/fixtures/test.png?foo=1">'
			. '<img src="https://other.com/web/ir/200x100!/fixtures/test.png">'
			. '<img srcset="/web/_public/ir/fixtures/test.png/200x100%21.webp 1x, /web/ir/400x/fixtures/test.png?format=webp 2x">'
			. '<a href="/web/_public/ir/fixtures/test.png/200x100%21.webp">x</a>',
			$generator->rewriteHtml($html),
		);
	}


	public function testRestoreDynamicUrls(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, webp: true);
		$resizer->process(self::IMAGE, '200x100!', 'webp');

		$dynamic = '<img src="/web/ir/200x100!/fixtures/test.png">'
			. '<img srcset="/web/ir/200x100!/fixtures/test.png 1x, /web/ir/400x/fixtures/test.png?format=webp 2x">';

		// round trip: dynamic -> static -> dynamic
		$static = $generator->rewriteHtml($dynamic);
		$this->assertStringContainsString('/web/_public/ir/fixtures/test.png/200x100%21.webp', $static);
		$this->assertSame(
			'<img src="/web/ir/200x100!/fixtures/test.png">'
			. '<img srcset="/web/ir/200x100!/fixtures/test.png 1x, /web/ir/400x/fixtures/test.png?format=webp 2x">',
			$generator->restoreDynamicUrls($static),
		);

		$this->assertSame(
			'<a href="https://example.com/web/ir/c10xc10/dir%20x/a.png">'
			. '<img src="https://other.com/web/_public/ir/a.png/x10.png">'
			. '<p>Text /web/_public/ir/a.png/x10.png</p>'
			. '<img src="/web/_public/ir/a.png/nonsense.png">',
			$generator->restoreDynamicUrls(
				'<a href="https://example.com/web/_public/ir/dir%20x/a.png/c10xc10.webp">'
				. '<img src="https://other.com/web/_public/ir/a.png/x10.png">'
				. '<p>Text /web/_public/ir/a.png/x10.png</p>'
				. '<img src="/web/_public/ir/a.png/nonsense.png">',
			),
		);
	}


	public function testRewriteHtmlWithoutFillFormat(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, webp: true);
		$resizer->process(self::IMAGE, 'x100', 'webp');

		$this->assertSame(
			'<img src="/web/_public/ir/fixtures/test.png/x100.webp"><img src="/web/ir/300x/fixtures/test.png">',
			$generator->rewriteHtml('<img src="/web/ir/x100/fixtures/test.png"><img src="/web/ir/300x/fixtures/test.png">', fillFormat: false),
		);
	}


	public function testRewriteHtmlWithoutStaticMode(): void
	{
		[$generator] = $this->create(null);
		$html = '<img src="/web/ir/300x/fixtures/test.png">';

		$this->assertSame($html, $generator->rewriteHtml($html));
	}


	public function testLatteStatic(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, webp: true);
		$resizer->process(self::IMAGE, 'c100xc100', 'webp');

		$control = $this->createMock(Control::class);
		$control->expects($this->never())->method('link');

		$this->assertSame(
			'/web/_public/ir/fixtures/test.png/c100xc100.webp|https://example.com/web/_public/ir/fixtures/test.png/c100xc100.webp',
			$this->render($generator, $control, "{rlink 'fixtures/test.png', 'c100xc100'}|{rlinkabs 'fixtures/test.png', 'c100xc100'}"),
		);
	}


	public function testLatteDynamicFillsFormat(): void
	{
		[$generator] = $this->create(self::PUBLIC_DIR, webp: true);

		$control = $this->createMock(Control::class);
		$control->expects($this->exactly(3))
			->method('link')
			->willReturnCallback(fn(string $destination, array $args): string => $destination . ' ' . json_encode($args, JSON_THROW_ON_ERROR));

		$this->assertSame(
			':Resizer:Resize: ["fixtures\/test.png","c100xc100","webp"]'
			. '|:Resizer:Resize: ["fixtures\/test.png",null,"webp"]'
			. '|//:Resizer:Resize: ["fixtures\/test.png","c100xc100","png"]',
			$this->render(
				$generator,
				$control,
				"{rlink 'fixtures/test.png', 'c100xc100'}|{rlink 'fixtures/test.png'}|{rlinkabs 'fixtures/test.png', 'c100xc100', 'png'}",
			),
		);
	}


	public function testLatteWithLinkGenerator(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, webp: true);
		$resizer->process(self::IMAGE, 'c100xc100', 'webp');

		$router = new RouteList;
		$router->withModule('Resizer')->addRoute('ir/<params=auto>/<file .+>', ['presenter' => 'Resize', 'action' => 'default']);
		$presenterFactory = new PresenterFactory;
		$presenterFactory->setMapping(['Resizer' => 'Nelson\Resizer\Presenters\*Presenter']);
		$linkGenerator = new LinkGenerator($router, new UrlScript('https://example.com/web/index.php', '/web/index.php'), $presenterFactory);

		$latte = new Engine;
		$latte->setLoader(new StringLoader);
		$latte->addExtension(new ResizerExtension($generator));
		$latte->addProvider('uiControl', $linkGenerator);

		// e-mails: always absolute, static when the thumbnail exists
		$this->assertSame(
			'https://example.com/web/_public/ir/fixtures/test.png/c100xc100.webp'
			. '|https://example.com/web/ir/300x/fixtures/test.png?format=webp',
			$latte->renderToString("{rlink 'fixtures/test.png', 'c100xc100'}|{rlink 'fixtures/test.png', '300x'}"),
		);
	}


	public function testLatteWithoutStaticMode(): void
	{
		[$generator] = $this->create(null, webp: true);

		$control = $this->createMock(Control::class);
		$control->expects($this->once())
			->method('link')
			->with(':Resizer:Resize:', ['fixtures/test.png', 'c100xc100'])
			->willReturn('/ir/c100xc100/fixtures/test.png');

		$this->assertSame(
			'/ir/c100xc100/fixtures/test.png',
			$this->render($generator, $control, "{rlink 'fixtures/test.png', 'c100xc100'}"),
		);
	}


	public function testSignedLinkForPhpCode(): void
	{
		[$generator] = $this->create(null, secret: UrlSignerTest::SECRET);
		$signature = $this->sign(self::IMAGE, 'c100xc100');

		$control = $this->createMock(Control::class);
		$control->expects($this->once())
			->method('link')
			->with(':Resizer:Resize:', [self::IMAGE, 'c100xc100', null, $signature])
			->willReturn('/ir/c100xc100/fixtures/test.png?s=' . $signature);

		$this->assertTrue($generator->isSigned());
		$this->assertSame(
			'/ir/c100xc100/fixtures/test.png?s=' . $signature,
			$generator->link($control, self::IMAGE, 'c100xc100'),
		);
	}


	public function testSignedLatteWithoutStaticMode(): void
	{
		[$generator] = $this->create(null, secret: UrlSignerTest::SECRET);
		$signature = $this->sign(self::IMAGE, 'c100xc100');

		$control = $this->createMock(Control::class);
		$control->expects($this->once())
			->method('link')
			->with(':Resizer:Resize:', [self::IMAGE, 'c100xc100', null, $signature])
			->willReturn('/ir/c100xc100/fixtures/test.png?s=' . $signature);

		$this->assertSame(
			'/ir/c100xc100/fixtures/test.png?s=' . $signature,
			$this->render($generator, $control, "{rlink 'fixtures/test.png', 'c100xc100'}"),
		);
	}


	public function testSignedLatteWithLinkGenerator(): void
	{
		[$generator] = $this->create(null, secret: UrlSignerTest::SECRET);

		$router = new RouteList;
		$router->withModule('Resizer')->addRoute('ir/<params=auto>/<file .+>', ['presenter' => 'Resize', 'action' => 'default']);
		$presenterFactory = new PresenterFactory;
		$presenterFactory->setMapping(['Resizer' => 'Nelson\Resizer\Presenters\*Presenter']);
		$linkGenerator = new LinkGenerator($router, new UrlScript('https://example.com/web/index.php', '/web/index.php'), $presenterFactory);

		$latte = new Engine;
		$latte->setLoader(new StringLoader);
		$latte->addExtension(new ResizerExtension($generator));
		$latte->addProvider('uiControl', $linkGenerator);

		// real routing: the signature ends up in the query string
		$this->assertSame(
			'https://example.com/web/ir/300x/fixtures/test.png?s=' . $this->sign(self::IMAGE, '300x'),
			$latte->renderToString("{rlink 'fixtures/test.png', '300x'}"),
		);
	}


	public function testRewriteHtmlSignsUrlsWithoutStaticMode(): void
	{
		[$generator] = $this->create(null, secret: UrlSignerTest::SECRET);
		$sig300 = $this->sign(self::IMAGE, '300x');
		$sigAuto = $this->sign('a b.png', null);

		$this->assertSame(
			'<img src="/web/ir/300x/fixtures/test.png?s=' . $sig300 . '">'
			. '<img src="/web/ir/300x/fixtures/test.png?format=png&amp;s=' . $sig300 . '">'
			// a stale or forged signature is replaced
			. '<img src="/web/ir/300x/fixtures/test.png?s=' . $sig300 . '">'
			. '<img src="/web/ir/auto/a%20b.png?s=' . $sigAuto . '">'
			// other query parameters: left as they are
			. '<img src="/web/ir/300x/fixtures/test.png?foo=1">',
			$generator->rewriteHtml(
				'<img src="/web/ir/300x/fixtures/test.png">'
				. '<img src="/web/ir/300x/fixtures/test.png?format=png">'
				. '<img src="/web/ir/300x/fixtures/test.png?s=forged">'
				. '<img src="/web/ir/auto/a%20b.png">'
				. '<img src="/web/ir/300x/fixtures/test.png?foo=1">',
			),
		);
	}


	public function testRewriteHtmlSignedUrlIsStable(): void
	{
		[$generator] = $this->create(null, secret: UrlSignerTest::SECRET);
		$html = '<img src="/web/ir/300x/fixtures/test.png?format=png&amp;s=' . $this->sign(self::IMAGE, '300x') . '">';

		$this->assertSame($html, $generator->rewriteHtml($html));
	}


	public function testRewriteHtmlSignedStaticMode(): void
	{
		[$generator, $resizer] = $this->create(self::PUBLIC_DIR, webp: true, secret: UrlSignerTest::SECRET);
		$resizer->process(self::IMAGE, 'x100', 'webp');

		$this->assertSame(
			// existing thumbnail: static URL, the signature is dropped
			'<img src="/web/_public/ir/fixtures/test.png/x100.webp">'
			// missing one: format filled in and signed
			. '<img src="/web/ir/300x/fixtures/test.png?format=webp&amp;s=' . $this->sign(self::IMAGE, '300x') . '">',
			$generator->rewriteHtml(
				'<img src="/web/ir/x100/fixtures/test.png?s=' . $this->sign(self::IMAGE, 'x100') . '">'
				. '<img src="/web/ir/300x/fixtures/test.png">',
			),
		);
	}


	public function testRestoreDynamicUrlsSigned(): void
	{
		[$generator] = $this->create(self::PUBLIC_DIR, secret: UrlSignerTest::SECRET);

		$this->assertSame(
			'<img src="/web/ir/c10xc10/dir%20x/a.png?s=' . $this->sign('dir x/a.png', 'c10xc10') . '">',
			$generator->restoreDynamicUrls('<img src="/web/_public/ir/dir%20x/a.png/c10xc10.webp">'),
		);
	}


	private function sign(string $file, ?string $params): string
	{
		return (string) (new UrlSigner($this->getConfig(null, secret: UrlSignerTest::SECRET)))->sign($file, $params);
	}


	private function render(ResizerLinkGenerator $generator, Control $control, string $template): string
	{
		$latte = new Engine;
		$latte->setLoader(new StringLoader);
		$latte->addExtension(new ResizerExtension($generator));
		$latte->addProvider('uiControl', $control);

		return $latte->renderToString($template);
	}


	public function testSrcset(): void
	{
		[$generator] = $this->create(null);

		// the source is 500x500: ifresize-600x and ifresize-700x are both 500 wide, the second one is skipped
		$this->assertSame(
			'/ir/100x/fixtures/test.png 100w, /ir/200x/fixtures/test.png 200w, /ir/ifresize-600x/fixtures/test.png 500w',
			$generator->srcset($this->createLinkStub(), self::IMAGE, ['100x', '200x', 'ifresize-600x', 'ifresize-700x']),
		);

		$this->assertSame(
			'/ir/c100xc50/fixtures/test.png?format=webp 100w',
			$generator->srcset($this->createLinkStub(), self::IMAGE, ['c100xc50'], 'webp'),
		);

		// unknown dimensions: no entries
		$this->assertSame('', $generator->srcset($this->createLinkStub(), 'does_not_exist.png', ['100x']));
	}


	public function testSrcsetSkipsParamsOverDimensionLimits(): void
	{
		[$generator] = $this->create(null, overrides: ['maxWidth' => 200, 'maxHeight' => 200]);

		// the resize presenter refuses c400xc200 (width) and c150xc250 (height), the limits themselves are allowed
		$this->assertSame(
			'/ir/c100xc50/fixtures/test.png 100w, /ir/c200xc100/fixtures/test.png 200w',
			$generator->srcset($this->createLinkStub(), self::IMAGE, ['c100xc50', 'c400xc200', 'c150xc250', 'c200xc100']),
		);
	}


	public function testPicture(): void
	{
		[$generator] = $this->create(null, webp: true, overrides: ['isJxlSupportedByServer' => true, 'upgradePng2Jxl' => true]);

		$this->assertSame(
			'<picture>'
			// formatPriority order (jxl, webp, avif), AVIF is not supported by the server
			. '<source type="image/jxl" srcset="/ir/100x/fixtures/test.png?format=jxl 100w, /ir/200x/fixtures/test.png?format=jxl 200w" sizes="50vw">'
			. '<source type="image/webp" srcset="/ir/100x/fixtures/test.png?format=webp 100w, /ir/200x/fixtures/test.png?format=webp 200w" sizes="50vw">'
			// the original format, the last params for src, width/height; null attributes are omitted
			. '<img src="/ir/200x/fixtures/test.png?format=png"'
			. ' srcset="/ir/100x/fixtures/test.png?format=png 100w, /ir/200x/fixtures/test.png?format=png 200w"'
			. ' width="200" height="200" alt="A &quot;test&quot;" sizes="50vw" loading="lazy" data-zoom>'
			. '</picture>',
			$generator->picture($this->createLinkStub(), self::IMAGE, ['100x', '200x'], [
				'sizes' => '50vw',
				'alt' => 'A "test"',
				'loading' => 'lazy',
				'class' => null,
				'data-zoom' => true,
			]),
		);
	}


	public function testPictureWithoutModernFormats(): void
	{
		// PNG upgrades to JXL disabled by default, WEBP not supported by the server
		[$generator] = $this->create(null, overrides: ['isJxlSupportedByServer' => true]);

		$this->assertSame(
			'<picture><img src="/ir/c80xc40/fixtures/test.png?format=png" srcset="/ir/c80xc40/fixtures/test.png?format=png 80w"'
			. ' width="80" height="40" alt=""></picture>',
			$generator->picture($this->createLinkStub(), self::IMAGE, ['c80xc40']),
		);
	}


	public function testLatteSrcsetPictureAndSize(): void
	{
		[$generator] = $this->create(null);

		$this->assertSame(
			'/ir/100x/fixtures/test.png 100w, /ir/200x/fixtures/test.png 200w'
			. '|<picture><img src="/ir/100x/fixtures/test.png?format=png" srcset="/ir/100x/fixtures/test.png?format=png 100w" width="100" height="100" alt="x"></picture>'
			. '|80x40',
			$this->render(
				$generator,
				$this->createLinkStub(),
				"{rsrcset 'fixtures/test.png', ['100x', '200x']}"
				. "|{rpicture 'fixtures/test.png', ['100x'], alt: 'x'}"
				. "|{var \$size = rsize('fixtures/test.png', 'c80xc40')}{\$size->getWidth()}x{\$size->getHeight()}",
			),
		);
	}


	public function testPictureWithPlaceholder(): void
	{
		[$generator] = $this->create(null);

		$html = $generator->picture($this->createLinkStub(), self::IMAGE, ['100x'], ['placeholder' => 'color', 'style' => 'border:0']);
		// the placeholder goes before the given style; the fixture is opaque
		$this->assertMatchesRegularExpression('~<img [^>]* style="background-color:#[0-9a-f]{6};border:0">~', $html);
		$this->assertStringNotContainsString('placeholder', $html);

		$html = $generator->picture($this->createLinkStub(), self::IMAGE, ['100x'], ['placeholder' => 'blur']);
		$this->assertMatchesRegularExpression('~ style="background:#[0-9a-f]{6} url\(&quot;data:image/svg\+xml;base64,[^"]+&quot;\) 0 0/100% 100% no-repeat"~', $html);

		$html = $generator->picture($this->createLinkStub(), self::IMAGE, ['100x'], ['placeholder' => false]);
		$this->assertStringNotContainsString('style=', $html);
	}


	public function testPictureWithInvalidPlaceholder(): void
	{
		[$generator] = $this->create(null);

		$this->expectException(\Nette\InvalidArgumentException::class);
		$generator->picture($this->createLinkStub(), self::IMAGE, ['100x'], ['placeholder' => 'blurry']);
	}


	public function testLattePlaceholder(): void
	{
		[$generator] = $this->create(null);

		$this->assertMatchesRegularExpression(
			'~^<img style="background-color:#[0-9a-f]{6}">\|<img style="background:#[0-9a-f]{6} url\(&quot;data:image/svg\+xml;base64,[^"]+&quot;\) 0 0/100% 100% no-repeat">$~',
			$this->render(
				$generator,
				$this->createLinkStub(),
				"<img n:attr=\"style: rplaceholder('fixtures/test.png', '100x')\">|<img n:attr=\"style: rplaceholder('fixtures/test.png', '100x', 'blur')\">",
			),
		);
	}


	/**
	 * n:attr escapes the value for HTML only - after decoding (as a browser does) the style is exactly
	 * the one from getPlaceholderStyle(), including quotes, colons, "#" and the data URI.
	 */
	public function testLattePlaceholderNAttrKeepsStyle(): void
	{
		[$generator] = $this->create(null);

		foreach (['color', 'blur'] as $mode) {
			$expected = $generator->getPlaceholderStyle(self::IMAGE, '100x', $mode);
			$this->assertNotSame('', $expected);

			$html = $this->render($generator, $this->createLinkStub(), "<img n:attr=\"style: rplaceholder('fixtures/test.png', '100x', '$mode')\">");

			$this->assertSame(
				$expected,
				self::getDecodedAttribute($html, 'style'),
				sprintf("Latte %s changed the '%s' placeholder style in n:attr.", Engine::Version, $mode),
			);
		}
	}


	/**
	 * Latte 3.1: an attribute whose whole value is one expression is an "expression attribute",
	 * escaped for HTML only (HtmlHelpers::formatStyleAttribute) - the style is kept exactly.
	 */
	public function testLattePlaceholderAsWholeStyleAttribute(): void
	{
		[$generator] = $this->create(null);

		foreach (['color', 'blur'] as $mode) {
			$expected = $generator->getPlaceholderStyle(self::IMAGE, '100x', $mode);

			foreach (["style=\"{rplaceholder('fixtures/test.png', '100x', '$mode')}\"", "style={rplaceholder('fixtures/test.png', '100x', '$mode')}"] as $attribute) {
				$html = $this->render($generator, $this->createLinkStub(), "<img $attribute>");

				$this->assertSame(
					$expected,
					self::getDecodedAttribute($html, 'style'),
					sprintf('Latte %s changed the placeholder style in <img %s>.', Engine::Version, $attribute),
				);
			}
		}
	}


	/**
	 * The pitfall the README warns about: an expression mixed with other text in style="..." is escaped for CSS
	 * too (backslashes before ":", "#", "(", ...), which breaks the declaration. If this test fails, Latte changed
	 * the behavior and the README note can be removed.
	 */
	public function testLatteStyleAttributeWithMoreTextEscapesCss(): void
	{
		[$generator] = $this->create(null);
		$expected = $generator->getPlaceholderStyle(self::IMAGE, '100x') . ';border:0';

		$html = $this->render($generator, $this->createLinkStub(), "<img style=\"{rplaceholder('fixtures/test.png', '100x')};border:0\">");
		$actual = self::getDecodedAttribute($html, 'style');

		$this->assertNotSame($expected, $actual, sprintf('Latte %s does not CSS-escape expressions in style="...;..." anymore.', Engine::Version));
		$this->assertStringContainsString('\\', $actual);
	}


	/**
	 * Value of an attribute decoded as a browser does.
	 */
	private static function getDecodedAttribute(string $html, string $name): string
	{
		if (!preg_match('~\s' . preg_quote($name, '~') . '="([^"]*)"~', $html, $match)) {
			self::fail("Attribute '$name' not found in: $html");
		}

		return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}


	public function testLatteSrcsetInvalidParams(): void
	{
		[$generator] = $this->create(null);

		$this->expectException(\Nette\InvalidArgumentException::class);
		$this->render($generator, $this->createLinkStub(), "{rsrcset 'fixtures/test.png', '100x'}");
	}


	/** Link stub building "/ir/<params>/<file>?format=<format>" from the link() arguments */
	private function createLinkStub(): Control
	{
		$control = $this->createStub(Control::class);
		$control->method('link')->willReturnCallback(
			static fn(string $destination, array $args): string => '/ir/' . $args[1] . '/' . $args[0]
				. (isset($args[2]) ? '?format=' . $args[2] : ''),
		);

		return $control;
	}


	/**
	 * @param array<string, mixed> $overrides ResizerConfigDTO properties
	 * @return array{ResizerLinkGenerator, Resizer}
	 */
	private function create(
		?string $publicCacheDir,
		bool $webp = false,
		?string $secret = null,
		array $overrides = [],
		?AccessGuard $accessGuard = null,
	): array {
		$config = $this->getConfig($publicCacheDir, $webp, $secret, $overrides);
		$httpRequest = new Request(new UrlScript('https://example.com/web/index.php', '/web/index.php'));
		$outputFormat = new OutputFormat($httpRequest, $config);
		$resizer = new Resizer($config, $outputFormat, $accessGuard);

		return [
			new ResizerLinkGenerator(
				$config,
				$outputFormat,
				$resizer,
				$httpRequest,
				new UrlSigner($config),
				new PlaceholderGenerator($resizer, $config),
				$accessGuard,
			),
			$resizer,
		];
	}


	/** @param array<string, mixed> $overrides ResizerConfigDTO properties */
	private function getConfig(?string $publicCacheDir, bool $webp = false, ?string $secret = null, array $overrides = []): ResizerConfig
	{
		$config = new ResizerConfigDTO;
		$config->tempDir = __DIR__ . '/../temp';
		$config->wwwDir = __DIR__;
		$config->publicCacheDir = $publicCacheDir;
		$config->library = 'Gd';
		$config->isWebpSupportedByServer = $webp;
		$config->secret = $secret;

		foreach ($overrides as $property => $value) {
			$config->$property = $value;
		}

		return new ResizerConfig($config);
	}
}
