<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * What a step declares as touched reaches the ledger on both ways a command runs.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use bookingextension_agent\local\wizard\interfaces\issue_code_provider_interface;
use bookingextension_agent\local\wizard\interfaces\skill_provider_interface;
use bookingextension_agent\local\wizard\services\confirm_run_service;
use bookingextension_agent\local\wizard\services\decision\agent_decision_service;
use bookingextension_agent\local\wizard\services\execution_observation_ledger;
use bookingextension_agent\local\wizard\services\security\authorization_service;
use bookingextension_agent\local\wizard\skill_registry;
use mod_booking\local\wizard\options\skills\add_price_category_skill;
use mod_booking\local\wizard\options\skills\search_options_skill;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/abstract_agent_testcase.php');
require_once(__DIR__ . '/scripted_llm_trait.php');

/**
 * What a step declares as touched reaches the ledger on both ways a command runs (Wunderbyte-GmbH#2898).
 *
 * The observation ledger is written at two places: after a confirmed command (confirm_run_service) and after a
 * command that runs without a confirmation (agent_decision_service). Both write it from the filtered results,
 * which do not carry a skill's declaration of touched objects; the declaration takes a way of its own beside
 * them. Two real skills, each with a declaration added to its result, run on the two ways: the declaration has
 * to be in the thread's ledger afterwards, and neither in the run record (the filtered results) nor in what the
 * caller gets back.
 *
 * The skills are real ones because the executor runs a skill only when the capability derived from its name
 * exists; a probe skill of a test cannot pass that gate.
 *
 * @group bookingextension_agent
 * @group bookingextension_agent_agent
 * @covers \bookingextension_agent\local\wizard\services\confirm_run_service
 * @covers \bookingextension_agent\local\wizard\services\decision\agent_decision_service
 * @covers \bookingextension_agent\local\wizard\services\execution_observation_ledger
 */
final class touched_objects_reach_the_ledger_test extends abstract_agent_testcase {
    use scripted_llm_trait;

    /**
     * Provider for the scripted planner of the confirm path.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->enforcegeneratetextassertion = false;
        $this->register_live_wunderbyte_provider(
            'test-dummy-key-not-used',
            'test-model',
            'test-model',
            'test-embedding',
            'https://llm.wunderbyte.at/v1/chat/completions',
            'https://llm.wunderbyte.at/v1/embeddings'
        );
    }

    /**
     * Release the scripted planner.
     */
    protected function tearDown(): void {
        $this->clear_scripted_planner();
        parent::tearDown();
    }

    /**
     * A registry with two real skills of mod_booking whose results carry a declaration in addition.
     *
     * @return skill_registry
     */
    private function registry_with_declaring_skills(): skill_registry {
        $search = new class extends search_options_skill {
            /**
             * The search, plus a declaration.
             *
             * @param array $preparedinput
             * @param int $contextid
             * @param int $userid
             * @return array
             */
            public function execute(array $preparedinput, int $contextid, int $userid): array {
                $result = parent::execute($preparedinput, $contextid, $userid);
                $result['touched_objects'] = [['type' => 'core:probe', 'action' => 'updated', 'ids' => [7, 8]]];
                return $result;
            }
        };
        $create = new class extends add_price_category_skill {
            /**
             * The new price category, plus a declaration.
             *
             * @param array $preparedinput
             * @param int $contextid
             * @param int $userid
             * @return array
             */
            public function execute(array $preparedinput, int $contextid, int $userid): array {
                $result = parent::execute($preparedinput, $contextid, $userid);
                $result['touched_objects'] = [['type' => 'core:probe', 'action' => 'created', 'ids' => [7, 8]]];
                return $result;
            }
        };

        $registry = new skill_registry();
        $registry->register(new class ([$search, $create]) implements skill_provider_interface {
            /** @var array */
            private array $skills;

            /**
             * Carry the skills.
             *
             * @param array $skills
             */
            public function __construct(array $skills) {
                $this->skills = $skills;
            }

            /**
             * The component of the wrapped skills, so that their name capabilities are the real ones.
             *
             * @return string
             */
            public function get_component(): string {
                return 'mod/booking';
            }

            /**
             * Skills.
             *
             * @return array
             */
            public function get_skills(): array {
                return $this->skills;
            }

            /**
             * None.
             *
             * @return array
             */
            public function get_contextual_prompt_packs(): array {
                return [];
            }

            /**
             * None.
             *
             * @return null
             */
            public function get_issue_code_provider(): ?issue_code_provider_interface {
                return null;
            }

            /**
             * None.
             *
             * @return array
             */
            public function get_prompt_guidance(): array {
                return [];
            }
        });
        return $registry;
    }

    /**
     * The filtered results of the thread's runs, as the run records hold them.
     *
     * @param int $threadid
     * @return array[]
     */
    private function run_results(int $threadid): array {
        global $DB;
        $results = [];
        foreach ($DB->get_records('bx_agent_ai_runs', ['threadid' => $threadid]) as $run) {
            foreach ((array)json_decode((string)($run->resultsjson ?? ''), true) as $result) {
                $results[] = (array)$result;
            }
        }
        return $results;
    }

    /**
     * A command that runs without a confirmation: the decision service writes the ledger.
     */
    public function test_a_command_without_confirmation_brings_its_declaration_into_the_ledger(): void {
        global $USER;
        $this->create_option('Yoga Morning');
        $this->setAdminUser();
        [$store, , $threadid] = $this->build_runtime();
        $threadid = (int)$threadid;

        $service = new agent_decision_service($this->registry_with_declaring_skills(), $store, new authorization_service());
        $decision = $service->process([
            'response_type' => 'skill_call',
            'message' => '',
            'commands' => [[
                'skill' => 'mod_booking.search_options',
                'version' => 1,
                'input' => ['query' => 'Yoga'],
                '_structural_validated' => true,
            ]],
        ], $threadid, $this->booking_contextid(), (int)$USER->id, 'en');

        $results = $this->run_results($threadid);
        $this->assertSame(['executed'], array_column($results, 'status'), json_encode([$decision, $results]));
        $this->assertSame(
            ['ids' => [7, 8], 'complete' => true],
            (new execution_observation_ledger($store))->get_touched_ids($threadid, 'core:probe', 'updated')
        );
        $this->assertStringNotContainsString('touched_objects', (string)json_encode($results));
        $this->assertStringNotContainsString('touched_objects', (string)json_encode($decision));
    }

    /**
     * A confirmed command: the confirm service writes the ledger.
     */
    public function test_a_confirmed_command_brings_its_declaration_into_the_ledger(): void {
        global $USER;
        // The admin: maintaining the price categories of the site is no right of a teacher.
        $this->setAdminUser();
        $userid = (int)$USER->id;
        [$store, , $threadid] = $this->build_runtime();
        $threadid = (int)$threadid;
        $contextid = $this->booking_contextid();

        $registry = $this->registry_with_declaring_skills();

        // Staged the way a turn stages it, so that the command carries its execution guard.
        $decision = (new agent_decision_service($registry, $store, new authorization_service()))->process([
            'response_type' => 'skill_call',
            'message' => '',
            'commands' => [[
                'skill' => 'mod_booking.add_price_category',
                'version' => 1,
                'input' => ['name' => 'Declared one', 'identifier' => 'declaredone', 'defaultvalue' => 12],
                '_structural_validated' => true,
            ]],
        ], $threadid, $contextid, $userid, 'en');
        $queueitemid = $this->resolve_queue_item_id_for_confirmation($decision, $threadid, $store);
        $this->assertNotSame('', $queueitemid, json_encode($decision));
        $this->assertSame([], $this->run_results($threadid), 'nothing ran before the confirmation');
        $this->install_scripted_planner([$this->planner_sufficient('done')], 'done');

        $payload = (new confirm_run_service($registry, $store, new authorization_service()))
            ->confirm($contextid, 0, $threadid, $userid, $queueitemid, false);

        $results = $this->run_results($threadid);
        $this->assertSame(['executed'], array_column($results, 'status'), json_encode([$payload, $results]));
        $this->assertSame(
            ['ids' => [7, 8], 'complete' => true],
            (new execution_observation_ledger($store))->get_touched_ids($threadid, 'core:probe', 'created')
        );
        $this->assertStringNotContainsString('touched_objects', (string)json_encode($results));
        $this->assertStringNotContainsString('touched_objects', (string)json_encode($payload));
    }
}
