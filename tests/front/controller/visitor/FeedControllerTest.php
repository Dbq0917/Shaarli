<?php

declare(strict_types=1);

namespace Shaarli\Front\Controller\Visitor;

use Shaarli\Feed\FeedBuilder;
use Shaarli\TestCase;
use Slim\Http\Request;
use Slim\Http\Response;

class FeedControllerTest extends TestCase
{
    use FrontControllerMockHelper;

    /** @var FeedController */
    protected $controller;

    public function setUp(): void
    {
        $this->createContainer();
        $this->useRealPageCacheManager();

        $this->container->feedBuilder = $this->createMock(FeedBuilder::class);

        $this->controller = new FeedController($this->container);
    }

    /**
     * Feed Controller - RSS default behaviour
     */
    public function testDefaultRssController(): void
    {
        $request = $this->createMock(Request::class);
        $response = new Response();

        $this->container->feedBuilder->expects(static::once())->method('setLocale');
        $this->container->feedBuilder->expects(static::once())->method('setHideDates')->with(false);
        $this->container->feedBuilder->expects(static::once())->method('setUsePermalinks')->with(true);

        // Save RainTPL assigned variables
        $assignedVariables = [];
        $this->assignTemplateVars($assignedVariables);

        $this->container->feedBuilder->method('buildData')->willReturn(['content' => 'data']);

        // Make sure that PluginManager hook is triggered
        $this->container->pluginManager
            ->expects(static::atLeastOnce())
            ->method('executeHooks')
            ->withConsecutive(['render_feed'])
            ->willReturnCallback(function (string $hook, array $data, array $param): void {
                if ('render_feed' === $hook) {
                    static::assertSame('data', $data['content']);

                    static::assertArrayHasKey('loggedin', $param);
                    static::assertSame('feed.rss', $param['target']);
                }
            })
        ;

        $result = $this->controller->rss($request, $response);

        static::assertSame(200, $result->getStatusCode());
        static::assertStringContainsString('application/rss', $result->getHeader('Content-Type')[0]);
        static::assertSame('feed.rss', (string) $result->getBody());
        static::assertSame('data', $assignedVariables['content']);
    }

    /**
     * Feed Controller - ATOM default behaviour
     */
    public function testDefaultAtomController(): void
    {
        $request = $this->createMock(Request::class);
        $response = new Response();

        $this->container->feedBuilder->expects(static::once())->method('setLocale');
        $this->container->feedBuilder->expects(static::once())->method('setHideDates')->with(false);
        $this->container->feedBuilder->expects(static::once())->method('setUsePermalinks')->with(true);

        // Save RainTPL assigned variables
        $assignedVariables = [];
        $this->assignTemplateVars($assignedVariables);

        $this->container->feedBuilder->method('buildData')->willReturn(['content' => 'data']);

        // Make sure that PluginManager hook is triggered
        $this->container->pluginManager
            ->expects(static::atLeastOnce())
            ->method('executeHooks')
            ->withConsecutive(['render_feed'])
            ->willReturnCallback(function (string $hook, array $data, array $param): void {
                if ('render_feed' === $hook) {
                    static::assertSame('data', $data['content']);

                    static::assertArrayHasKey('loggedin', $param);
                    static::assertSame('feed.atom', $param['target']);
                }
            })
        ;

        $result = $this->controller->atom($request, $response);

        static::assertSame(200, $result->getStatusCode());
        static::assertStringContainsString('application/atom', $result->getHeader('Content-Type')[0]);
        static::assertSame('feed.atom', (string) $result->getBody());
        static::assertSame('data', $assignedVariables['content']);
    }

    /**
     * Feed Controller - ATOM with parameters
     */
    public function testAtomControllerWithParameters(): void
    {
        $request = $this->createMock(Request::class);
        $request->method('getParams')->willReturn(['parameter' => 'value']);
        $response = new Response();

        // Save RainTPL assigned variables
        $assignedVariables = [];
        $this->assignTemplateVars($assignedVariables);

        $this->container->feedBuilder
            ->method('buildData')
            ->with('atom', ['parameter' => 'value'])
            ->willReturn(['content' => 'data'])
        ;

        // Make sure that PluginManager hook is triggered
        $this->container->pluginManager
            ->expects(static::atLeastOnce())
            ->method('executeHooks')
            ->withConsecutive(['render_feed'])
            ->willReturnCallback(function (string $hook, array $data, array $param): void {
                if ('render_feed' === $hook) {
                    static::assertSame('data', $data['content']);

                    static::assertArrayHasKey('loggedin', $param);
                    static::assertSame('feed.atom', $param['target']);
                }
            })
        ;

        $result = $this->controller->atom($request, $response);

        static::assertSame(200, $result->getStatusCode());
        static::assertStringContainsString('application/atom', $result->getHeader('Content-Type')[0]);
        static::assertSame('feed.atom', (string) $result->getBody());
        static::assertSame('data', $assignedVariables['content']);
    }

    /**
     * A cache invalidation happening while the feed is being generated must
     * not let the outdated result resurrect the purged cache (regression test).
     */
    public function testRssInvalidationDuringRebuildDoesNotResurrectStaleCache(): void
    {
        $request = $this->createMock(Request::class);
        $response = new Response();

        $assignedVariables = [];
        $this->assignTemplateVars($assignedVariables);
        $this->container->feedBuilder->method('buildData')->willReturn(['content' => 'data']);

        $pageUrl = page_url($this->container->environment);
        $cacheFile = 'sandbox/front-controller-pagecache/' . sha1($pageUrl) . '.cache';

        // Simulate a cache entry left by a previous (still valid) generation.
        $this->container->pageCacheManager->getCachePage($pageUrl)->cache('old feed content');
        static::assertFileExists($cacheFile);

        // A bookmark is saved before the next feed request: the existing cache
        // is purged and the invalidation generation is bumped.
        $this->container->pageCacheManager->invalidateCaches();
        static::assertFileNotExists($cacheFile);

        // While the feed is being rebuilt, another save invalidates the cache.
        $invalidationsLeft = 1;
        $this->container->feedBuilder
            ->method('setLocale')
            ->willReturnCallback(function () use (&$invalidationsLeft): void {
                if ($invalidationsLeft > 0) {
                    $this->container->pageCacheManager->invalidateCaches();
                    $invalidationsLeft--;
                }
            })
        ;

        $rebuiltResponse = $this->controller->rss($request, $response);

        // The response is still served, but the result generated before the
        // invalidation is not written back to the cache.
        static::assertSame('feed.rss', (string) $rebuiltResponse->getBody());
        static::assertFileNotExists($cacheFile);

        // The following request regenerates a fresh feed and caches it again.
        $freshResponse = $this->controller->rss($request, new Response());
        static::assertSame('feed.rss', (string) $freshResponse->getBody());
        static::assertFileExists($cacheFile);
        static::assertSame('feed.rss', file_get_contents($cacheFile));
    }
}
