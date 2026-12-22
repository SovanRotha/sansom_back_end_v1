<?php

namespace App\Http\Middleware;

use App\Services\ActivityLogger;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Logs every request that changes something: what kind of record, which one, the names of the
 * fields sent and whether it worked. Values are never logged, so the log holds no amounts,
 * names or passwords.
 */
class LogActivity
{
    /** @var list<string> Requests that only mark something as read, or change nothing. */
    private const SKIPPED = [
        'PATCH notifications/read-all',
        'PATCH notifications/{notification}/read',
        'PATCH ai/insights/{insight}/read',
        'POST exchange-rates/convert',
    ];

    /** @var list<string> Fields whose very name is enough; they are left out altogether. */
    private const SECRET_FIELDS = ['password', 'password_confirmation', 'current_password', 'token'];

    public function __construct(private readonly ActivityLogger $logger) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Reading is not logged, except when it was refused: that is someone trying a door.
        $reading = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) && $response->getStatusCode() !== 403;
        if ($reading || $request->user() === null) {
            return $response;
        }

        try {
            $route = $request->route();
            $address = $request->method().' '.preg_replace('#^api/#', '', (string) $route?->uri());
            if (in_array($address, self::SKIPPED, true)) {
                return $response;
            }

            $name = (string) $route?->getName();
            $named = $name !== '' && ! str_ends_with($name, '.');
            $record = collect($route?->parameters() ?? [])->first(fn (mixed $value): bool => $value instanceof Model || is_numeric($value));
            $resource = $named ? preg_replace('/^admin\./', '', substr($name, 0, (int) strrpos($name, '.'))) : null;

            $this->logger->log($request, $named ? $name : $address, $request->user(), [
                'record_type' => $resource ?: null,
                'record_id' => $record instanceof Model ? (int) $record->getKey() : ($record === null ? $this->createdId($response) : (int) $record),
                'fields' => array_values(array_diff(array_keys($request->except(['_method'])), self::SECRET_FIELDS)) ?: null,
                'status' => $response->getStatusCode(),
            ]);
        } catch (Throwable $exception) {
            // The log must never stop the change itself.
            report($exception);
        }

        return $response;
    }

    /** The id of a record that was just added. */
    private function createdId(Response $response): ?int
    {
        if ($response->getStatusCode() !== 201) {
            return null;
        }
        $id = json_decode((string) $response->getContent(), true)['data']['id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }
}
