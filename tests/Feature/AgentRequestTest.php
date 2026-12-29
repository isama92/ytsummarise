<?php

declare(strict_types=1);

use App\Services\Ai\Agents\CheckStructuredOutput;
use App\Services\Ai\Agents\CreateSummary;
use App\Services\Ai\Agents\TranslateSummary;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Responses\AgentResponse;

/*
 * What the SDK really sends. Faking an agent stops short of the request, so an SDK update can
 * change what goes over the wire while every other test stays green - which is how both of the
 * things below changed in laravel/ai 1.x.
 */

test('a structured agent tells the provider to enforce its schema', function (string $agent): void {
    Http::fake(['ai.test/api/chat/completions' => Http::response([
        'id' => 'test',
        'model' => 'test-model',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => '{"ok":true}'],
            'finish_reason' => 'stop',
        ]],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
    ])]);

    (new $agent)->prompt('anything');

    Http::assertSent(fn (Request $request): bool => $request['response_format']['type'] === 'json_schema'
        && $request['response_format']['json_schema']['strict'] === true);
})->with([CheckStructuredOutput::class, CreateSummary::class, TranslateSummary::class]);

/*
 * SummaryBudget allows for two tries and ten seconds between them. More than that, and the worker
 * kills a step in the middle of a model call.
 */
test('the sdk repeats a prompt no more than the step budget allows for', function (string $retryAfter, int $sent): void {
    Sleep::fake();

    Http::fake(['ai.test/api/chat/completions' => Http::response([], 503, ['Retry-After' => $retryAfter])]);

    expect(fn (): AgentResponse => (new CreateSummary)->prompt('anything'))->toThrow(ProviderOverloadedException::class);

    Http::assertSentCount($sent);
})->with([
    'a wait it accepts' => ['10', 2],
    'a wait it does not' => ['11', 1],
]);
