<?php

declare(strict_types=1);

namespace Illuminate\Support\Defer;

/**
 * Laravel 11 class the message child flushes after the controller. The
 * package's dev dependencies run an older Laravel without defer(), where the
 * missing class turns every handled message into an extra error frame. Loaded
 * only when the real class is absent.
 */
class DeferredCallbackCollection
{
    public function invokeWhen(?callable $callback = null): void
    {
    }
}
