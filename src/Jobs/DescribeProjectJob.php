<?php

namespace ClarionApp\ProjectPortfolio\Jobs;

use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\ProjectPortfolio\Analysis\ModelGateway;
use ClarionApp\ProjectPortfolio\Describe\DescribeOutcome;
use ClarionApp\ProjectPortfolio\Describe\DescriptionClaim;
use ClarionApp\ProjectPortfolio\Describe\DescriptionClaims;
use ClarionApp\ProjectPortfolio\Describe\DescriptionPrompt;
use ClarionApp\ProjectPortfolio\Describe\DescriptionWriter;
use ClarionApp\ProjectPortfolio\Describe\MaterialOutcome;
use ClarionApp\ProjectPortfolio\Describe\MaterialReader;
use ClarionApp\ProjectPortfolio\Describe\RequestBound;
use ClarionApp\ProjectPortfolio\Support\AmbientContext;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One link of a description run: at most one model request.
 *
 * The payload is the node id, the run id and the queued token only (never
 * a project or any material). A second delivery (`attempts() > 1`), a job
 * for another node and a copy whose token the lane no longer waits for do
 * nothing. Otherwise: claim one project, read its material under the
 * scan's gates, build the request, ask the chosen server and model once
 * for the project's owner, and record the outcome. Recording also
 * continues or ends the run; this job does nothing after it.
 *
 * Context `run_id`/`task_budget_id` are hidden for the job and put back in
 * a `finally`. Every failure after the claim is recorded as a failed
 * attempt; the job never throws, so nothing reaches `failed_jobs`.
 */
class DescribeProjectJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 2;

    public bool $failOnTimeout = false;

    public int $timeout;

    public function __construct(
        public string $nodeId,
        public string $runId,
        public string $token,
    ) {
        $this->timeout = RequestBound::seconds();
    }

    public function handle(ModelGateway $gateway): void
    {
        if ($this->attempts() > 1 || NodeIdentity::current() !== $this->nodeId) {
            return;
        }

        $ambient = AmbientContext::hide();

        try {
            $claim = DescriptionClaims::claim($this->nodeId, $this->runId, $this->token, Carbon::now());
            if ($claim === null) {
                return;
            }

            try {
                $outcome = $this->describe($claim, $gateway);
            } catch (Throwable $e) {
                self::log($e);
                $outcome = DescribeOutcome::failed(OneShotFailureKind::Failed, ModelGateway::UNAVAILABLE);
            }

            DescriptionWriter::record($claim, $outcome, Carbon::now());
        } catch (Throwable $e) {
            // The attempt lapses with its lease; the next sweep ends the run.
            self::log($e);
        } finally {
            AmbientContext::restore($ambient);
        }
    }

    /** Read the material and, when there is some, make the one request. */
    private function describe(DescriptionClaim $claim, ModelGateway $gateway): DescribeOutcome
    {
        $material = MaterialReader::read($claim->nodeId, $claim->projectId);
        if ($material->kind !== MaterialOutcome::READY || $material->material === null) {
            return DescribeOutcome::fromMaterial($material);
        }

        $prompt = DescriptionPrompt::build($material->material);

        $result = $gateway->ask(
            $claim->ownerId,
            $claim->serverId,
            $claim->model,
            $prompt['instructions'],
            $prompt['text'],
        );

        return DescribeOutcome::fromResult($result, $material->material->fingerprint);
    }

    private static function log(Throwable $e): void
    {
        Log::warning('project-portfolio: a description attempt failed', ['exception' => $e::class]);
    }
}
