<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Service;

use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * Does something the way a visitor who is not logged in sees the shop, whoever runs it and wherever.
 *
 *  - **With a request of its own.** Since silvershop/core 6.1 a price needs a request with a session (the active
 *    currency is kept there), and a cron job has none, so asking for a price threw. In the browser (a task started at
 *    dev/tasks) the session is the one of the person who started it, with their currency and cart. So the work always
 *    gets a fresh request with an empty session, with the address of the site.
 *  - **As nobody.** A queued job runs as the person who planned it, and a shop can have prices for a customer group
 *    (silvershop/discounts' specific prices) or products only some people may buy.
 *  - **On the live site**, so drafts and their prices stay out.
 *
 * Everything is as it was afterwards, for the other jobs in the same run.
 */
class PublicView
{
    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(callable $callback, string $stage = Versioned::LIVE): mixed
    {
        $injector = Injector::inst();
        $previous = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;

        // Links keep the address and scheme of the site; the request below has neither by itself.
        $request = self::request(Director::absoluteBaseURL());
        $controller = Controller::create();
        $controller->setRequest($request);
        $controller->pushCurrent();
        $injector->registerService($request, HTTPRequest::class);

        try {
            return Member::actAs(null, static fn (): mixed => Versioned::withVersionedMode(
                static function () use ($callback, $stage): mixed {
                    Versioned::set_stage($stage);
                    self::forgetStock();

                    return $callback();
                }
            ));
        } finally {
            $controller->popCurrent();
            if ($previous instanceof HTTPRequest) {
                $injector->registerService($previous, HTTPRequest::class);
            } else {
                $injector->unregisterNamedObject(HTTPRequest::class);
            }
        }
    }

    /**
     * Let silvershop/stock read the stock again. It remembers what it read for the whole request, and a queue that
     * handles many jobs is one long request.
     */
    public static function forgetStock(): void
    {
        /** @var string $stock only suggested */
        $stock = 'SilverShop\Stock\Extensions\ProductStockExtension';
        if (method_exists($stock, 'flushStockCache')) {
            $stock::flushStockCache();
        }
    }

    private static function request(string $baseURL): HTTPRequest
    {
        $request = new HTTPRequest('GET', '/');
        $request->setSession(new Session([]));

        $scheme = parse_url($baseURL, PHP_URL_SCHEME);
        $host = parse_url($baseURL, PHP_URL_HOST);
        $port = parse_url($baseURL, PHP_URL_PORT);
        if (is_string($scheme) && $scheme !== '') {
            $request->setScheme(strtolower($scheme));
        }
        if (is_string($host) && $host !== '') {
            $request->addHeader('Host', $host . (is_int($port) ? ':' . $port : ''));
        }

        return $request;
    }
}
