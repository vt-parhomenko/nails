<?php

/*
 * Один HTTP-запит через ядро Laravel в окремому процесі PHP — для тестів гонок (ParallelRequests): кожен процес має
 * власний застосунок і власні з'єднання з БД, як окремий воркер Octane.
 *
 *   php tests/Support/Concurrency/http-request.php '<json: {method, uri, headers, body}>'
 *
 * Оточення (DB_DATABASE тестового процесу, APP_ENV=testing тощо) успадковується від процесу тесту. siteverify
 * Turnstile підмінено успішною відповіддю тестового ключа: процес не ходить у мережу.
 * Друкує JSON {status, headers, body}.
 */

use App\Platform\Security\Turnstile\TurnstileVerifier;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../../../vendor/autoload.php';

/** @var array{method: string, uri: string, headers: array<string, string>, body: array<string, mixed>|null} $input */
$input = json_decode($argv[1] ?? '{}', true, flags: JSON_THROW_ON_ERROR);

$app = require __DIR__.'/../../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

Http::preventStrayRequests();
Http::fake([TurnstileVerifier::SITEVERIFY_URL => Http::response([
    'success' => true,
    'hostname' => 'example.com',
    'error-codes' => [],
    'metadata' => ['result_with_testing_key' => true],
])]);

$server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'];

foreach ($input['headers'] as $name => $value) {
    $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
}

$request = Request::create(
    $input['uri'],
    $input['method'],
    server: $server,
    content: $input['body'] === null ? null : json_encode($input['body'], JSON_THROW_ON_ERROR),
);

$response = $kernel->handle($request);

echo json_encode([
    'status' => $response->getStatusCode(),
    'headers' => array_map(fn (array $values) => $values[0] ?? null, $response->headers->all()),
    'body' => json_decode((string) $response->getContent(), true),
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

$kernel->terminate($request, $response);
