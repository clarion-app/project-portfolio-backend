<?php

namespace Tests\Unit\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\ProjectPortfolio\Models\AnalysisSetting;
use ClarionApp\ProjectPortfolio\Models\DescribeLane;
use ClarionApp\ProjectPortfolio\Models\DescriptionRequest;
use ClarionApp\ProjectPortfolio\Models\ModelTest;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The description columns and the four per-node models.
 *
 * Every string a model, a user or the disk supplies is cut in the model
 * before saving: the description to 1,000 characters, model names and
 * failure sentences to 255 (multibyte-safe, control characters removed,
 * whitespace collapsed). The setting, the run lane, the request ledger and
 * the model tests stay on their node: none of them is bridged.
 */
class DescriptionModelsTest extends TestCase
{
    // --- Project: the bridged description columns ---

    #[Test]
    public function a_long_multibyte_description_is_cut_to_1000_characters_on_one_line(): void
    {
        // 3,000 characters of 3-byte text, with control characters and whitespace runs.
        $raw = "  \x01\x7f".str_repeat("日本\t\n ", 750);
        $this->assertGreaterThan(3000, mb_strlen($raw, 'UTF-8'), 'premise: the input is over 3,000 characters');

        $project = $this->newProject(['description' => $raw]);

        $expected = mb_substr(trim(str_repeat('日本 ', 750)), 0, 1000, 'UTF-8');
        $this->assertSame(1000, mb_strlen($expected, 'UTF-8'), 'premise: the expected value is 1,000 characters');
        $this->assertSame($expected, $project->description, 'description is cut to 1,000 characters, whitespace collapsed, controls removed');

        $project->save();
        $this->assertSame($expected, Project::whereKey($project->getKey())->value('description'), 'the cut value is what is stored');
    }

    #[Test]
    public function a_long_model_name_is_cut_to_255_characters(): void
    {
        $raw = str_repeat('é', 300)."\x00";

        $project = $this->newProject(['description_model' => $raw]);

        $this->assertSame(str_repeat('é', 255), $project->description_model, 'description_model is cut to 255 characters');

        $project->save();
        $this->assertSame(str_repeat('é', 255), Project::whereKey($project->getKey())->value('description_model'));
    }

    #[Test]
    public function the_description_time_is_a_datetime(): void
    {
        $project = $this->newProject(['description_at' => '2026-12-09 10:11:12']);

        $this->assertInstanceOf(CarbonInterface::class, $project->description_at, 'description_at is cast to a datetime');
        $this->assertSame('2026-12-09 10:11:12', $project->description_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function the_description_fingerprint_is_stored_as_given(): void
    {
        $fingerprint = hash('sha256', 'material');

        $project = $this->newProject([
            'description'             => 'A tool.',
            'description_at'          => Carbon::parse('2026-12-09 10:00:00'),
            'description_model'       => 'portfolio-model',
            'description_fingerprint' => $fingerprint,
        ]);
        $project->save();

        $stored = DB::table('project_portfolio_projects')->where('id', $project->getKey())->first();
        $this->assertNotNull($stored, 'the project is stored');
        $this->assertSame('A tool.', $stored->description);
        $this->assertSame('portfolio-model', $stored->description_model);
        $this->assertSame($fingerprint, $stored->description_fingerprint);
    }

    // --- ProjectLocation: the failure sentence ---

    #[Test]
    public function a_long_describe_reason_is_cut_to_255_characters(): void
    {
        $location = new ProjectLocation([
            'node_id'         => self::NODE_A,
            'project_id'      => (string) Str::uuid(),
            'holder_epoch'    => 1,
            'path'            => '/a',
            'path_hash'       => str_repeat('a', 64),
            'next_check_at'   => Carbon::now(),
            'describe_reason' => "The \x1b[31mserver\n  said ".str_repeat('ü', 400),
        ]);

        $expected = mb_substr('The [31mserver said '.str_repeat('ü', 400), 0, 255, 'UTF-8');
        $this->assertSame($expected, $location->describe_reason, 'describe_reason is cut to 255 characters on one line');

        $location->save();
        $this->assertSame(
            $expected,
            DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->value('describe_reason'),
        );
    }

    // --- ModelTest: the tested model and its failure sentence ---

    #[Test]
    public function a_model_test_cuts_its_model_and_its_reason_to_255_characters(): void
    {
        $test = new ModelTest([
            'node_id'   => self::NODE_A,
            'user_id'   => (string) Str::uuid(),
            'server_id' => (string) Str::uuid(),
            'model'     => str_repeat('м', 300),
            'state'     => 'failed',
            'reason'    => "Refused: \n\t".str_repeat('x', 400),
        ]);

        $this->assertSame(str_repeat('м', 255), $test->model, 'model is cut to 255 characters');
        $this->assertSame(mb_substr('Refused: '.str_repeat('x', 400), 0, 255), $test->reason, 'reason is cut to 255 characters on one line');
    }

    // --- DescribeLane: the owners skipped in a run ---

    #[Test]
    public function the_lanes_skipped_owners_round_trip_as_a_json_list(): void
    {
        $owners = [(string) Str::uuid(), (string) Str::uuid()];

        $lane = new DescribeLane(['node_id' => self::NODE_A, 'run_skip_users' => $owners]);

        $this->assertSame($owners, $lane->run_skip_users, 'read back as the same list');
        $this->assertSame($owners, json_decode((string) $lane->getAttributes()['run_skip_users'], true), 'stored as a JSON list');

        $lane->save();
        $this->assertSame($owners, DescribeLane::where('node_id', self::NODE_A)->first()?->run_skip_users, 'the list survives a save');
    }

    // --- None of the per-node models is bridged ---

    #[Test]
    public function the_per_node_models_use_no_bridge_trait(): void
    {
        foreach ([AnalysisSetting::class, DescribeLane::class, DescriptionRequest::class, ModelTest::class] as $model) {
            $this->assertTrue(class_exists($model), "premise: {$model} exists");
            $this->assertNotContains(
                EloquentMultiChainBridge::class,
                class_uses_recursive($model),
                "{$model} stays on its node and must not use the bridge trait"
            );
        }
    }

    private function newProject(array $attributes): Project
    {
        return new Project($attributes + [
            'user_id'        => $this->makeUser()->id,
            'node_id'        => self::NODE_A,
            'location_key'   => (string) Str::uuid(),
            'holder_epoch'   => 1,
            'name'           => 'alpha',
            'directory_name' => 'alpha',
            'kind'           => 'git',
            'first_seen_at'  => Carbon::now(),
        ]);
    }
}
