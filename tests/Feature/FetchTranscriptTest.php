<?php

declare(strict_types=1);

use App\Services\YouTube\Actions\FetchTranscript;
use App\Services\YouTube\Enums\TranscriptPresence;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessStartFailedException;

/**
 * yt-dlp metadata, cut down to the keys the action reads.
 *
 * @param  array<string, mixed>  $subtitles
 * @param  array<string, mixed>  $automatic
 */
function metadata(?string $language, array $subtitles = [], array $automatic = []): string
{
    return (string) json_encode([
        'language' => $language,
        'subtitles' => $subtitles,
        'automatic_captions' => $automatic,
    ]);
}

/**
 * One caption track as yt-dlp lists it: the same words in seven formats, only one of them json3.
 *
 * @return array<int, array<string, string>>
 */
function track(string $url): array
{
    return [
        ['ext' => 'srv1', 'url' => $url.'&fmt=srv1'],
        ['ext' => 'vtt', 'url' => $url.'&fmt=vtt'],
        ['ext' => 'json3', 'url' => $url],
    ];
}

/**
 * A caption track's own answer, in the shape YouTube really returns.
 *
 * @param  array<int, array<string, mixed>>  $events
 */
function captions(array $events): void
{
    Http::fake(['www.youtube.com/api/timedtext*' => Http::response(['events' => $events])]);
}

function transcript(): FetchTranscript
{
    return app(FetchTranscript::class);
}

test('a video with subtitles is transcribed', function (): void {
    fakeTranscript('We are no strangers to love.');

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->presence)->toBe(TranscriptPresence::Found)
        ->and($result->text)->toBe('We are no strangers to love.')
        ->and($result->language)->toBe('en');
});

test('the right video is asked about, without a shell', function (): void {
    fakeTranscript();

    transcript()->execute('dQw4w9WgXcQ');

    Process::assertRan(function (PendingProcess $process): bool {
        /*
         * An array command and not a string, which is what keeps a video id out of a shell.
         * Asserted rather than assumed: the id reaches here from a request, and the day
         * somebody interpolates it into a string this is what says so.
         */
        expect($process->command)->toBeArray();

        $command = ytDlpCommand($process);

        return str_contains($command, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ')
            && str_contains($command, '--dump-single-json')
            && str_contains($command, '--skip-download')
            /* Or a link that happens to name a playlist fetches every video in it. */
            && str_contains($command, '--no-playlist')
            /*
             * And the command means the same thing on every machine. yt-dlp reads
             * /etc/yt-dlp.conf and ~/.config/yt-dlp/config before any of these arguments, so
             * without this a developer's own config file silently rewrites what the queue
             * worker runs - and anything in it that writes to stdout breaks the json.
             */
            && str_contains($command, '--ignore-config');
    });
});

test('the binary is the configured one', function (): void {
    fakeTranscript();

    config()->set('summaries.transcript.binary', '/opt/bin/yt-dlp');

    transcript()->execute('dQw4w9WgXcQ');

    Process::assertRan(fn (PendingProcess $process): bool => str_starts_with(ytDlpCommand($process), '/opt/bin/yt-dlp '));
});

/*
 * A written track is punctuated and spelled; an automatic one is a wall of lowercase guesses.
 * Both are there for a lot of videos, so which one is taken is worth pinning.
 */
test('a track somebody wrote is preferred to one YouTube guessed', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        subtitles: ['en' => track('https://www.youtube.com/api/timedtext?written=1')],
        automatic: ['en' => track('https://www.youtube.com/api/timedtext?guessed=1')],
    )));

    captions([['segs' => [['utf8' => 'The written one.']]]]);

    transcript()->execute('dQw4w9WgXcQ');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'written=1'));
});

test('a video with only automatic captions is still transcribed', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        automatic: ['en' => track('https://www.youtube.com/api/timedtext?guessed=1')],
    )));

    captions([['segs' => [['utf8' => 'The guessed one.']]]]);

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->presence)->toBe(TranscriptPresence::Found)
        ->and($result->text)->toBe('The guessed one.');
});

/*
 * The trap in this data, and the reason the track is chosen by language rather than by taking
 * whatever is first. automatic_captions holds YouTube's transcription of the audio *and* a
 * machine translation of it into every language it supports - a hundred and fifty-seven of them,
 * alphabetically, so the first is Abkhazian. Taking that would summarise an English video from
 * its Abkhazian translation, and nothing downstream could tell.
 */
test('a machine translation is not mistaken for the transcription', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        automatic: [
            'ab' => track('https://www.youtube.com/api/timedtext?lang=ab'),
            'aa' => track('https://www.youtube.com/api/timedtext?lang=aa'),
            'en-orig' => track('https://www.youtube.com/api/timedtext?lang=en-orig'),
            'nl' => track('https://www.youtube.com/api/timedtext?lang=nl'),
        ],
    )));

    captions([['segs' => [['utf8' => 'The English one.']]]]);

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->language)->toBe('en');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'lang=en-orig'));
});

/*
 * The same trap from the other side: `-orig` is how YouTube labels its transcription of the
 * original audio, so where both are present it is the one that is not a translation.
 */
test('the original-language track wins over a translation into the same language', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'nl',
        automatic: [
            'nl' => track('https://www.youtube.com/api/timedtext?lang=nl'),
            'nl-orig' => track('https://www.youtube.com/api/timedtext?lang=nl-orig'),
        ],
    )));

    captions([['segs' => [['utf8' => 'De originele.']]]]);

    transcript()->execute('dQw4w9WgXcQ');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'lang=nl-orig'));
});

/*
 * The language decides whether the summary gets translated afterwards, so a video in Dutch has
 * to arrive as Dutch rather than as whatever tag YouTube happened to write.
 */
test('the language comes back as a primary subtag', function (string $tag, string $expected): void {
    Process::fake(fn () => Process::result(metadata(
        $tag,
        subtitles: [$tag => track('https://www.youtube.com/api/timedtext?tagged=1')],
    )));

    captions([['segs' => [['utf8' => 'Some words.']]]]);

    expect(transcript()->execute('dQw4w9WgXcQ')->language)->toBe($expected);
})->with([
    'plain' => ['nl', 'nl'],
    'regional' => ['pt-BR', 'pt'],
    'numeric region' => ['es-419', 'es'],
    'uppercase' => ['EN', 'en'],
]);

/*
 * Without a language there is no way to tell the transcription from the translations, so the
 * `-orig` suffix is the fallback: the key carrying it names the language the video was in.
 */
test('a video yt-dlp will not name the language of falls back to the original track', function (): void {
    Process::fake(fn () => Process::result(metadata(
        null,
        automatic: [
            'ab' => track('https://www.youtube.com/api/timedtext?lang=ab'),
            'de-orig' => track('https://www.youtube.com/api/timedtext?lang=de-orig'),
        ],
    )));

    captions([['segs' => [['utf8' => 'Die Worte.']]]]);

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->presence)->toBe(TranscriptPresence::Found)
        ->and($result->language)->toBe('de');
});

test('a video with no captions at all has none rather than a fault', function (): void {
    Process::fake(fn () => Process::result(metadata('en')));

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->presence)->toBe(TranscriptPresence::Missing)
        ->and($result->text)->toBeNull();

    /* And nothing was fetched, because there was nothing to fetch. */
    Http::assertNothingSent();
});

/*
 * Told apart from having no captions, because only one of the two is worth asking again about.
 */
test('a yt-dlp that will not answer leaves the transcript unavailable', function (): void {
    Log::spy();

    ytDlpFails();

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Unavailable);

    Http::assertNothingSent();

    Log::shouldHaveReceived('warning')->once();
});

test('a yt-dlp that is not installed leaves the transcript unavailable', function (): void {
    Log::spy();

    Process::fake(fn (): never => throw new ProcessStartFailedException(
        new Symfony\Component\Process\Process(['test-yt-dlp']),
        'The command could not be found.',
    ));

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Unavailable);

    Log::shouldHaveReceived('warning')->once();
});

test('a yt-dlp that answers with something that is not json leaves the transcript unavailable', function (): void {
    Log::spy();

    Process::fake(fn () => Process::result('<html>a proxy with opinions</html>'));

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Unavailable);

    Log::shouldHaveReceived('warning')->once();
});

/*
 * A caption url is signed and carries an expiry, and the client appends the whole thing to its
 * exception message - so logging that message raw puts back exactly what taking the host without
 * its query was there to keep out. The same trap .ai/rules/services.md records for Saloon, on
 * the other http client.
 */
test('a caption url does not reach the log when the track cannot be reached', function (): void {
    Log::spy();

    Process::fake(fn () => Process::result(metadata(
        'en',
        subtitles: ['en' => track('https://www.youtube.com/api/timedtext?signature=s3cr3t-signature')],
    )));

    Http::fake([
        'www.youtube.com/api/timedtext*' => fn (): never => throw new ConnectionException(
            'cURL error 28: Operation timed out for https://www.youtube.com/api/timedtext?signature=s3cr3t-signature',
        ),
    ]);

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Unavailable);

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
        expect(json_encode($context))->not->toContain('s3cr3t-signature');

        /* And still says what went wrong, which is the half worth keeping. */
        return str_contains($context['exception'], 'Operation timed out')
            && $context['host'] === 'www.youtube.com';
    })->once();
});

test('a caption track that does not arrive leaves the transcript unavailable', function (): void {
    Log::spy();

    Process::fake(fn () => Process::result(metadata(
        'en',
        subtitles: ['en' => track(CAPTION_URL)],
    )));

    Http::fake(['www.youtube.com/api/timedtext*' => Http::response(status: 503)]);

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Unavailable);

    Log::shouldHaveReceived('warning')->once();
});

/*
 * A 2xx carrying html rather than json, which is what a captive portal answers with. Response
 * json() decodes without throwing and hands back null, so this is a value rather than an
 * exception - but it is still nothing to summarise.
 */
test('a caption track answering with something unusable leaves the transcript unavailable', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        subtitles: ['en' => track(CAPTION_URL)],
    )));

    Http::fake(['www.youtube.com/api/timedtext*' => Http::response('<html>sign in to continue</html>')]);

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Unavailable);
});

/*
 * "There is a manual track" and "there is a manual track I can read" are different questions,
 * and conflating them wrote videos off as having no subtitles while their automatic
 * transcription sat unread beside them - permanently, since no_transcript does not invite
 * another attempt.
 */
test('a manual track in an unreadable format falls through to the automatic one', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        subtitles: ['en' => [['ext' => 'vtt', 'url' => 'https://www.youtube.com/api/timedtext?written=1']]],
        automatic: ['en' => track('https://www.youtube.com/api/timedtext?guessed=1')],
    )));

    captions([['segs' => [['utf8' => 'The guessed one.']]]]);

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->presence)->toBe(TranscriptPresence::Found)
        ->and($result->text)->toBe('The guessed one.');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'guessed=1'));
});

/* The same, for a language listed with no entries at all rather than with unusable ones. */
test('a manual track with nothing in it falls through to the automatic one', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        subtitles: ['en' => []],
        automatic: ['en' => track('https://www.youtube.com/api/timedtext?guessed=1')],
    )));

    captions([['segs' => [['utf8' => 'The guessed one.']]]]);

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Found);
});

/*
 * yt-dlp reports whatever the uploader set as the audio language, which is occasionally wrong.
 * A video declared English whose only tracks are Dutch is still a video with a transcript, and
 * it is read as Dutch: the declared tag is a preference, and the one the -orig suffix names
 * wins over it. The test below has the same shape with a competing English translation, which
 * is what makes the order between them matter.
 */
test('a video whose declared language has no track is read as the one it really is', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        automatic: [
            'ab' => track('https://www.youtube.com/api/timedtext?lang=ab'),
            'nl-orig' => track('https://www.youtube.com/api/timedtext?lang=nl-orig'),
        ],
    )));

    captions([['segs' => [['utf8' => 'De originele.']]]]);

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->presence)->toBe(TranscriptPresence::Found)
        /* And read as Dutch, so it is translated afterwards rather than taken for English. */
        ->and($result->language)->toBe('nl');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'lang=nl-orig'));
});

/*
 * The Abkhazian trap entered from the other side, and the reason -orig is read before the
 * uploader's own tag rather than after it.
 *
 * Every video with automatic captions carries a machine translation into every supported
 * language. So a video declared English whose audio is Dutch finds an English *translation* on
 * the first pass, and nl-orig - the actual transcription - is never reached. The summary would
 * then be built from a machine translation, isEnglish() would be true so it would never be
 * translated, and the outline would record the language as English. Nothing anywhere would say
 * the words came second-hand.
 */
test('the original track wins over a translation into the declared language', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        automatic: [
            'en' => track('https://www.youtube.com/api/timedtext?lang=en-translated'),
            'nl-orig' => track('https://www.youtube.com/api/timedtext?lang=nl-orig'),
        ],
    )));

    captions([['segs' => [['utf8' => 'De originele.']]]]);

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->language)->toBe('nl');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'lang=nl-orig'));
});

/*
 * With nothing to contradict it, the uploader's tag is still the answer - most videos have no
 * automatic captions at all, so it is the only thing left to go on.
 */
test('the declared language is used when there is no original track to check it against', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'nl',
        subtitles: ['nl' => track('https://www.youtube.com/api/timedtext?lang=nl')],
    )));

    captions([['segs' => [['utf8' => 'De originele.']]]]);

    expect(transcript()->execute('dQw4w9WgXcQ')->language)->toBe('nl');
});

/*
 * A video with real, human-written subtitles that nothing names a language for. Refusing here
 * reported it as having no subtitles at all - permanently, since no_transcript does not invite
 * another attempt - while the track sat there readable.
 *
 * Safe because it is the manual map: every entry in it is something the uploader uploaded. The
 * hundred and fifty machine translations that make guessing dangerous are in the automatic map,
 * which this fallback never touches.
 */
test('a video with subtitles but no language anywhere still gets a transcript', function (): void {
    Process::fake(fn () => Process::result(metadata(
        null,
        subtitles: ['en' => track('https://www.youtube.com/api/timedtext?manual=1')],
    )));

    captions([['segs' => [['utf8' => 'Real subtitles.']]]]);

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->presence)->toBe(TranscriptPresence::Found)
        ->and($result->text)->toBe('Real subtitles.')
        /* Taken from the key, since there is nothing else to take it from. */
        ->and($result->language)->toBe('en');
});

/*
 * And the fallback stays out of the automatic map even then, because that is where guessing
 * costs an English video summarised from its Abkhazian translation.
 */
test('the last resort does not reach into the automatic captions', function (): void {
    Process::fake(fn () => Process::result(metadata(
        null,
        automatic: ['ab' => track('https://www.youtube.com/api/timedtext?lang=ab')],
    )));

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Missing);

    Http::assertNothingSent();
});

/*
 * One language keyed twice, which YouTube does: `en` and `en-GB` are both English. Keeping only
 * the first matching key meant an empty or unreadable one won the race and the readable one
 * beside it was never looked at.
 */
test('a readable track is found under a second key for the same language', function (array $subtitles): void {
    Process::fake(fn () => Process::result(metadata('en', subtitles: $subtitles)));

    captions([['segs' => [['utf8' => 'British subtitles.']]]]);

    $result = transcript()->execute('dQw4w9WgXcQ');

    expect($result->presence)->toBe(TranscriptPresence::Found)
        ->and($result->text)->toBe('British subtitles.');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'gb=1'));
})->with([
    'the first key is empty' => [[
        'en' => [],
        'en-GB' => [['ext' => 'json3', 'url' => 'https://www.youtube.com/api/timedtext?gb=1']],
    ]],
    'the first key is unreadable' => [[
        'en' => [['ext' => 'vtt', 'url' => 'https://www.youtube.com/api/timedtext?vtt=1']],
        'en-GB' => [['ext' => 'json3', 'url' => 'https://www.youtube.com/api/timedtext?gb=1']],
    ]],
]);

/*
 * The fallback stops there, deliberately. "Any track at all" would be the Abkhazian translation
 * of an English video, which is worse than no summary because nothing downstream could tell.
 */
test('a video with only translations and no original track has no transcript', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        automatic: [
            'ab' => track('https://www.youtube.com/api/timedtext?lang=ab'),
            'nl' => track('https://www.youtube.com/api/timedtext?lang=nl'),
        ],
    )));

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Missing);

    Http::assertNothingSent();
});

/*
 * A track offered in every format but the one that is data, with nothing else to fall back to.
 * Missing rather than unavailable: the captions are there and this cannot read them, which
 * asking again will not change.
 */
test('a track offered in no usable format counts as having none', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        subtitles: ['en' => [['ext' => 'vtt', 'url' => CAPTION_URL]]],
    )));

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Missing);

    Http::assertNothingSent();
});

/*
 * The reason json3 is asked for by name. YouTube emits the rolling scroll as its own event for
 * every line - "keep the previous line up" - carrying a newline rather than words, and a naive
 * read of a subtitle format re-emits every sentence several times. Here it is a skipped key.
 */
test('the rolling scroll of an automatic track is not read as words', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        automatic: ['en' => track(CAPTION_URL)],
    )));

    /* Exactly the shape a real automatic track has: a window, then lines with appends between. */
    captions([
        ['tStartMs' => 0, 'dDurationMs' => 211879, 'id' => 1],
        ['tStartMs' => 320, 'segs' => [['utf8' => '[Music]']]],
        ['tStartMs' => 18790, 'aAppend' => 1, 'segs' => [['utf8' => "\n"]]],
        ['tStartMs' => 18800, 'segs' => [['utf8' => 'We are'], ['utf8' => ' no'], ['utf8' => ' strangers']]],
        ['tStartMs' => 21790, 'aAppend' => 1, 'segs' => [['utf8' => "\n"]]],
        ['tStartMs' => 21800, 'segs' => [['utf8' => 'to'], ['utf8' => ' love.']]],
    ]);

    expect(transcript()->execute('dQw4w9WgXcQ')->text)
        ->toBe('[Music] We are no strangers to love.');
});

/*
 * Music videos do this: every event is a sound-effect caption, which reads as a transcript and
 * summarises as nothing. Missing rather than unavailable, because asking again gets the same
 * track back.
 */
test('a track carrying no words at all counts as having none', function (): void {
    Process::fake(fn () => Process::result(metadata(
        'en',
        subtitles: ['en' => track(CAPTION_URL)],
    )));

    captions([
        ['tStartMs' => 0, 'segs' => [['utf8' => '   ']]],
        ['tStartMs' => 100, 'aAppend' => 1, 'segs' => [['utf8' => "\n"]]],
    ]);

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Missing);
});

/*
 * Every one of these is somebody else's json rather than something this application wrote, so
 * a key of the wrong type has to be an absence rather than a type error inside a queued job.
 */
test('metadata of the wrong shape is survived', function (mixed $subtitles, mixed $automatic): void {
    Process::fake(fn (): FakeProcessResult => Process::result((string) json_encode([
        'language' => 'en',
        'subtitles' => $subtitles,
        'automatic_captions' => $automatic,
    ])));

    expect(transcript()->execute('dQw4w9WgXcQ')->presence)->toBe(TranscriptPresence::Missing);
})->with([
    'both a string' => ['nonsense', 'nonsense'],
    'both null' => [null, null],
    'entries not lists' => [['en' => 'nonsense'], ['en' => 'nonsense']],
    'entries without a url' => [['en' => [['ext' => 'json3']]], []],
    'a url of the wrong type' => [['en' => [['ext' => 'json3', 'url' => 12]]], []],
]);
