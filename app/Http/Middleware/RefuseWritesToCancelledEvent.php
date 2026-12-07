<?php

namespace App\Http\Middleware;

use App\Models\Event;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Freeze a Cancelled Event: every write to a route that binds an `{event}` is
 * refused, whoever makes it.
 *
 * It sits on the whole API group rather than on chosen routes, so a write
 * route added later is frozen without anyone remembering to ask. It runs after
 * route binding, which is what turns `{event}` into the Event it reads, and
 * before the controller, so no validation or authorisation answer can leak
 * past it. Reads pass untouched: a Cancelled Event is readable by link.
 *
 * It is registered in bootstrap/app.php after SubstituteBindings in the
 * middleware priority list, so `{event}` is bound whatever order a route
 * lists its own middleware in.
 */
class RefuseWritesToCancelledEvent
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $event = $request->route('event');

        if ($event instanceof Event) {
            $event->ensureIsNotCancelled();
        }

        return $next($request);
    }
}
