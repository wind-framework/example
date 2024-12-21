<?php

use Amp\DeferredFuture;
use Monolog\Logger;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\SimpleCache\CacheInterface;
use Wind\Event\Event;
use Wind\Log\LogFactory;
use Wind\Queue\QueueFactory;

/**
 * Get object safe for async object creating
 *
 * @template T
 * @param string|class-string<T> $id Entry name or a class name.
 * @return mixed|T
 */
function asyncSafeResolve(string $id) {
    static $resolved = [];
    static $resolving = [];

    if (in_array($id, $resolved)) {
        return di()->get($id);
    } elseif (!isset($resolving[$id])) {
        $deferred = new DeferredFuture();
        $resolving[$id] = $deferred->getFuture();
        try {
            $object = di()->get($id);
            $resolved[] = $id;
            $deferred->complete($object);
            return $object;
        } finally {
            unset($resolving[$id]);
        }
    } else {
        return $resolving[$id]->await();
    }
}

/**
 * Get cache instance
 * @return CacheInterface
 */
function cache() {
    // return di()->get(CacheInterface::class);
    return asyncSafeResolve(CacheInterface::class);
}

/**
 * Get queue client
 * @param string $queue
 * @return \Wind\Queue\Queue
 */
function queue($queue='default') {
    return di()->get(QueueFactory::class)->get($queue);
}

function dispatchEvent(Event $event) {
    return di()->get(EventDispatcherInterface::class)->dispatch($event);
}

/**
 * Get logger
 *
 * @param string $name
 * @param string $group
 * @return Logger
 */
function getLogger($name='app', $group='default') {
    return di()->get(LogFactory::class)->get($name, $group);
}
