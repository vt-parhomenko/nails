<?php

use App\Platform\Security\SecretRedactor;
use App\Platform\Security\SentryScrubber;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\State\Scope;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Sentry\UserDataBag;

/*
 * Скрабер Sentry (арх. 13.2.1, задача 2.1.1): токен бота, Bearer, телефони й чутливі ключі не потрапляють у подію
 * Sentry — ні в повідомлення й винятки, ні в аргументи кадрів, запит, extra, contexts, теги, ні в breadcrumbs (URL
 * HTTP-запиту до Bot API з токеном у шляху).
 */

function sentryBotToken(): string
{
    return '7012345678:AAH-FakeToken_ForTests-0123456789abcd';
}

it('scrubs the bot token, phones and secrets from every part of an event', function () {
    $token = sentryBotToken();
    $event = Event::createEvent();
    $event->setMessage("Bot API failed for {$token}", ["https://api.telegram.org/bot{$token}/getMe"], "Bot API failed for {$token}");
    $exception = new ExceptionDataBag(new RuntimeException('boom'));
    $exception->setValue("cURL error for https://api.telegram.org/bot{$token}/sendMessage");
    $exception->setStacktrace(new Stacktrace([new Frame('call', 'app/Telegram.php', 10, vars: ['token' => $token, 'url' => "bot{$token}", 'phone' => '+380671234567'])]));
    $event->setExceptions([$exception]);
    $event->setRequest([
        'url' => "https://api.example.ua/webhooks/telegram/x?token={$token}",
        'headers' => ['X-Telegram-Bot-Api-Secret-Token' => ['webhook-secret'], 'Authorization' => ['Bearer abc.def'], 'Accept' => ['application/json']],
        'cookies' => ['session' => 'x'],
    ]);
    $event->setExtra(['credentials' => 'cipher', 'note' => "токен {$token}"]);
    $event->setContext('job', ['payload' => "{\"token\":\"{$token}\"}", 'phone' => '0671234567']);
    $event->setTags(['url' => "/bot{$token}/getMe"]);
    $event->setTransaction("POST /bot{$token}/getMe");
    $event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', null, ['url' => "https://api.telegram.org/bot{$token}/getMe", 'status_code' => 401])]);
    $event->setUser(new UserDataBag('user-1', 'olena@example.com', '203.0.113.7'));

    $scrubbed = SentryScrubber::beforeSend($event);
    $serialized = (string) json_encode([
        $scrubbed->getMessage(), $scrubbed->getMessageParams(), $scrubbed->getMessageFormatted(), $scrubbed->getExceptions()[0]->getValue(),
        $scrubbed->getExceptions()[0]->getStacktrace()?->getFrames()[0]->getVars(), $scrubbed->getRequest(), $scrubbed->getExtra(),
        $scrubbed->getContexts(), $scrubbed->getTags(), $scrubbed->getTransaction(), $scrubbed->getBreadcrumbs()[0]->getMetadata(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    expect($serialized)->not->toContain('AAH-FakeToken')
        ->not->toContain('webhook-secret')
        ->not->toContain('abc.def')
        ->not->toContain('1234567')
        ->toContain(SecretRedactor::REDACTED)
        ->and($scrubbed->getRequest()['headers']['Accept'])->toBe(['application/json'])
        ->and($scrubbed->getBreadcrumbs()[0]->getMetadata()['status_code'])->toBe(401)
        ->and($scrubbed->getUser()?->getIpAddress())->toBeNull()
        ->and($scrubbed->getUser()?->getEmail())->toBeNull()
        ->and($scrubbed->getUser()?->getId())->toBe('user-1');
});

it('scrubs breadcrumbs as they are recorded', function () {
    $token = sentryBotToken();
    $breadcrumb = SentryScrubber::beforeBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_ERROR, Breadcrumb::TYPE_DEFAULT, 'log',
        "Telegram 401 for bot{$token}", ['init_data' => 'query_id=AAH&user=...', 'authorization' => 'Bearer x']));

    expect((string) json_encode([$breadcrumb->getMessage(), $breadcrumb->getMetadata()]))->not->toContain('AAH-FakeToken')
        ->not->toContain('query_id')
        ->not->toContain('Bearer x');
});

it('sends no secret through a Sentry client configured from config/sentry.php', function () {
    $transport = new class implements TransportInterface
    {
        /** @var list<Event> */
        public array $events = [];

        public function send(Event $event): Result
        {
            $this->events[] = $event;

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    };

    $client = ClientBuilder::create([
        'dsn' => 'https://public@o0.ingest.de.sentry.io/1',
        'before_send' => config('sentry.before_send'),
        'before_breadcrumb' => config('sentry.before_breadcrumb'),
        'send_default_pii' => config('sentry.send_default_pii'),
    ])->setTransport($transport)->getClient();

    $scope = new Scope;
    $scope->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', null, ['url' => 'https://api.telegram.org/bot'.sentryBotToken().'/getMe']));
    $client->captureException(new RuntimeException('Telegram rejected bot'.sentryBotToken().' for +380671234567'), $scope);

    expect($transport->events)->toHaveCount(1)
        ->and(config('sentry.send_default_pii'))->toBeFalse()
        ->and((string) json_encode([$transport->events[0]->getExceptions()[0]->getValue(), $transport->events[0]->getBreadcrumbs()[0]->getMetadata()], JSON_UNESCAPED_SLASHES))
        ->not->toContain('AAH-FakeToken')
        ->not->toContain('1234567');
});
