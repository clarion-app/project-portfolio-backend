<?php

namespace ClarionApp\ProjectPortfolio\Jobs;

use ClarionApp\ProjectPortfolio\Analysis\ModelGateway;
use ClarionApp\ProjectPortfolio\Describe\DescriptionText;
use ClarionApp\ProjectPortfolio\Describe\RequestBound;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use ClarionApp\ProjectPortfolio\Support\AmbientContext;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One Test of a server and model: a single small fixed
 * request with no project material, to exactly the tested server and
 * model, for the user who pressed Test.
 *
 * A second delivery of the same job (`attempts() > 1`) and a copy whose
 * token no longer matches a queued row do nothing. The claim moves the row
 * to `running` and clears the token; the result is written only while the
 * row is still that claimed test. Never throws.
 */
class TestAnalysisModelJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const INSTRUCTIONS = 'Reply with the single word OK.';

    public const TEXT = 'This is a connection test from Clarion\'s project portfolio. Reply with OK.';

    private const REASON_MAX_CHARACTERS = 255;

    public int $tries = 2;

    public bool $failOnTimeout = false;

    public int $timeout;

    public function __construct(
        public string $testId,
        public string $token,
    ) {
        $this->timeout = RequestBound::seconds();
    }

    public function handle(ModelGateway $gateway): void
    {
        if ($this->attempts() > 1) {
            return;
        }

        $ambient = AmbientContext::hide();

        try {
            $claimed = $this->claim();
            if ($claimed === null) {
                return;
            }

            try {
                $result = $gateway->ask(
                    (string) $claimed->user_id,
                    (string) $claimed->server_id,
                    (string) $claimed->model,
                    self::INSTRUCTIONS,
                    self::TEXT,
                );

                if (! $result->succeeded()) {
                    $this->record($claimed, ModelTest::FAILED, (string) $result->reason);
                } elseif (DescriptionText::clean((string) $result->text) === null) {
                    $this->record($claimed, ModelTest::FAILED, DescriptionText::NO_USABLE_TEXT);
                } else {
                    $this->record($claimed, ModelTest::SUCCEEDED, null);
                }
            } catch (Throwable) {
                $this->record($claimed, ModelTest::FAILED, ModelGateway::UNAVAILABLE);
            }
        } catch (Throwable) {
            // Nothing more to do: an unclaimed or unrecordable test reads as
            // abandoned once past its bound, and a new one is allowed.
        } finally {
            AmbientContext::restore($ambient);
        }
    }

    /** Take the queued row this job was queued for, or null when it is not that row any more. */
    private function claim(): ?ModelTest
    {
        return DB::transaction(function (): ?ModelTest {
            /** @var ModelTest|null $test */
            $test = ModelTest::query()->whereKey($this->testId)->lockForUpdate()->first();

            if ($test === null || $test->state !== ModelTest::QUEUED || $test->token !== $this->token) {
                return null;
            }

            $test->fill([
                'state'      => ModelTest::RUNNING,
                'token'      => null,
                'started_at' => Carbon::now(),
            ]);
            $test->save();

            return $test;
        });
    }

    /**
     * Write the result, only while the row is still the test this job
     * claimed: a new test that replaced an abandoned one has a later
     * `queued_at`, so it is never overwritten.
     */
    private function record(ModelTest $claimed, string $state, ?string $reason): void
    {
        ModelTest::query()
            ->whereKey($claimed->getKey())
            ->where('state', ModelTest::RUNNING)
            ->where('queued_at', $claimed->getRawOriginal('queued_at'))
            ->update([
                'state'       => $state,
                'finished_at' => Carbon::now(),
                'reason'      => TextCut::line($reason, self::REASON_MAX_CHARACTERS),
            ]);
    }
}
