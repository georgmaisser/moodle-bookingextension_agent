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
 * The conversation keeps as data which objects a step created, updated or deleted.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use advanced_testcase;
use context_system;
use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\orchestrator;
use bookingextension_agent\local\wizard\services\assistant_state_guidance_service;
use bookingextension_agent\local\wizard\services\completed_command_history_service;
use bookingextension_agent\local\wizard\services\execution\execution_feedback_service;
use bookingextension_agent\local\wizard\services\execution_observation_ledger;
use bookingextension_agent\local\wizard\services\mcp\mcp_execution_service;
use bookingextension_agent\local\wizard\services\planner_catalog_service;
use bookingextension_agent\local\wizard\services\runtime_context_block_builder;

/**
 * The conversation keeps as data which objects a step created, updated or deleted (Wunderbyte-GmbH#2898).
 *
 * Praxissuite row K3-b (thread 12440): a course was filled with pages and a quiz, the next message asked for three
 * chapters instead of four, and the skill could not know that the content in the course was this conversation's own
 * work - nothing kept the ids of what a step had created. A skill result now declares them (`touched_objects`:
 * groups of type, action and ids) and the observation ledger stores them per entry.
 *
 * The declaration is stored, not sent: it is no part of the filtered results (which go to the client, into the run
 * record and into the synchronizer's input), the rows the ledger hands to the model's context do not carry it, and
 * the MCP path does not pass it to its client.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \bookingextension_agent\local\wizard\services\execution_observation_ledger
 * @covers     \bookingextension_agent\local\wizard\services\execution\execution_feedback_service
 * @covers     \bookingextension_agent\local\wizard\services\mcp\mcp_execution_service
 */
final class touched_objects_ledger_test extends advanced_testcase {
    /** @var string The metadata key the ledger stores its entries under. */
    private const LEDGER_KEY = '_execution_observations_v1';

    /**
     * A thread of the admin at the system context.
     *
     * @return array{0: conversation_store, 1: int, 2: int}
     */
    private function thread(): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        $ctxid = (int)context_system::instance()->id;
        $store = new conversation_store();
        $threadid = (int)$store->get_or_create_thread((int)get_admin()->id, $ctxid)->id;
        return [$store, $threadid, $ctxid];
    }

    /**
     * One group of a declaration.
     *
     * @param string $type
     * @param string $action
     * @param array $ids
     * @return array
     */
    private function group(string $type, string $action, array $ids): array {
        return ['type' => $type, 'action' => $action, 'ids' => $ids];
    }

    /**
     * The ledger stores what the steps declared, and the reader returns it by kind and action over all entries.
     */
    public function test_the_ledger_keeps_what_the_steps_declared(): void {
        [$store, $threadid] = $this->thread();
        $ledger = new execution_observation_ledger($store);

        $ledger->append_from_results($threadid, [
            ['skill' => 'course.scaffold_course_content', 'status' => 'executed', 'observation_full' => 'Content created.'],
            ['skill' => 'mod_booking.create_option', 'status' => 'executed', 'observation_full' => 'Option created.'],
        ], ['run_id' => 1, execution_observation_ledger::RESULT_TOUCHED_OBJECTS => [
            0 => ['groups' => [$this->group('core:course_module', 'created', [812, 813])], 'complete' => true],
            1 => ['groups' => [
                $this->group('mod_booking:option', 'created', [2225]),
                $this->group('core:course_module', 'updated', [900]),
            ], 'complete' => true],
        ]]);
        $ledger->append_from_results($threadid, [
            ['skill' => 'course.scaffold_course_content', 'status' => 'executed', 'observation_full' => 'More content.'],
        ], ['run_id' => 2, execution_observation_ledger::RESULT_TOUCHED_OBJECTS => [
            0 => ['groups' => [$this->group('core:course_module', 'created', [813, 820])], 'complete' => true],
        ]]);

        $this->assertSame(
            ['ids' => [812, 813, 820], 'complete' => true],
            $ledger->get_touched_ids($threadid, 'core:course_module', 'created'),
            'both runs, each id once'
        );
        $read = static fn(string $type, string $action): array => $ledger->get_touched_ids($threadid, $type, $action);
        $this->assertSame(['ids' => [900], 'complete' => true], $read('core:course_module', 'updated'));
        $this->assertSame(['ids' => [2225], 'complete' => true], $read('mod_booking:option', 'created'));
        $this->assertSame(['ids' => [], 'complete' => true], $read('mod_booking:option', 'deleted'));
    }

    /**
     * A result without a declaration leaves its entry as it was before: no new key.
     */
    public function test_an_entry_without_a_declaration_stays_as_before(): void {
        [$store, $threadid] = $this->thread();
        $ledger = new execution_observation_ledger($store);

        $ledger->append_from_results($threadid, [
            ['skill' => 'mod_booking.search_options', 'status' => 'executed', 'observation_full' => '3 options found.'],
        ], ['run_id' => 1]);

        $entries = (array)$store->get_thread_metadata_value($threadid, self::LEDGER_KEY);
        $this->assertCount(1, $entries);
        $this->assertArrayNotHasKey('touched_objects', $entries[0]);
        $this->assertArrayNotHasKey('touched_complete', $entries[0]);
        $this->assertSame(['ids' => [], 'complete' => true], $ledger->get_touched_ids($threadid, 'core:course_module', 'created'));
    }

    /**
     * Only what ran is kept: a declaration beside a result that did not execute is not stored.
     */
    public function test_only_an_executed_result_is_kept(): void {
        [$store, $threadid] = $this->thread();
        $ledger = new execution_observation_ledger($store);
        $declaration = [$this->group('core:course_module', 'created', [812])];

        $this->assertNull(execution_observation_ledger::declared_touched_objects(
            ['status' => 'error', 'touched_objects' => $declaration]
        ));
        $this->assertNull(execution_observation_ledger::declared_touched_objects(['status' => 'executed']));
        $this->assertSame(
            ['groups' => $declaration, 'complete' => true],
            execution_observation_ledger::declared_touched_objects(['status' => 'executed', 'touched_objects' => $declaration])
        );

        $ledger->append_from_results($threadid, [
            ['skill' => 'course.scaffold_course_content', 'status' => 'error', 'observation_full' => 'Nothing was created.'],
        ], ['run_id' => 1, execution_observation_ledger::RESULT_TOUCHED_OBJECTS => [
            0 => ['groups' => $declaration, 'complete' => true],
        ]]);

        $entries = (array)$store->get_thread_metadata_value($threadid, self::LEDGER_KEY);
        $this->assertCount(1, $entries);
        $this->assertArrayNotHasKey('touched_objects', $entries[0]);
    }

    /**
     * Declarations in a foreign form.
     *
     * @return array[]
     */
    public static function foreign_forms(): array {
        $good = ['type' => 'core:course_module', 'action' => 'created', 'ids' => [812]];
        return [
            'no list at all' => ['812, 813'],
            'an empty list' => [[]],
            'one group instead of a list of groups' => [$good],
            'a group that is no array' => [[$good, 'core:course_module']],
            'no type' => [[['action' => 'created', 'ids' => [812]]]],
            'a type without a kind' => [[['type' => 'course_module'] + $good]],
            'a type with capitals' => [[['type' => 'Core:Course_Module'] + $good]],
            'a type longer than 64 characters' => [[['type' => 'core:' . str_repeat('x', 60)] + $good]],
            'an action the engine does not know' => [[['action' => 'replaced'] + $good]],
            'no ids' => [[['type' => 'core:course_module', 'action' => 'created']]],
            'an empty id list' => [[['ids' => []] + $good]],
            'the id zero' => [[['ids' => [0]] + $good]],
            'a negative id' => [[['ids' => [-5]] + $good]],
            'a fraction as id' => [[['ids' => [1.5]] + $good]],
            'a word as id' => [[['ids' => ['abc']] + $good]],
            'one good and one foreign group' => [[$good, ['action' => 'replaced'] + $good]],
        ];
    }

    /**
     * A declaration in a foreign form is dropped as a whole, never taken over in part.
     *
     * @dataProvider foreign_forms
     * @param mixed $raw
     */
    public function test_a_declaration_in_a_foreign_form_is_dropped_whole($raw): void {
        $this->assertNull(execution_observation_ledger::normalize_touched_objects($raw));
        $this->assertNull(execution_observation_ledger::declared_touched_objects(
            ['status' => 'executed', 'touched_objects' => $raw]
        ));
    }

    /**
     * Ids may come as numbers or as strings of digits (database ids); equal groups are merged, ids are unique.
     */
    public function test_a_declaration_is_brought_into_one_form(): void {
        $normalized = execution_observation_ledger::normalize_touched_objects([
            $this->group('mod_booking:option', 'created', ['2225', 2226]),
            $this->group('core:course_module', 'deleted', [7]),
            $this->group('mod_booking:option', 'created', [2226, 2227]),
        ]);

        $this->assertSame([
            'groups' => [
                $this->group('mod_booking:option', 'created', [2225, 2226, 2227]),
                $this->group('core:course_module', 'deleted', [7]),
            ],
            'complete' => true,
        ], $normalized);
    }

    /**
     * A declaration above the cap is cut and marked, and the reader then says that its list is incomplete.
     */
    public function test_a_long_declaration_is_cut_and_marked_incomplete(): void {
        [$store, $threadid] = $this->thread();
        $cap = execution_observation_ledger::MAX_TOUCHED_IDS;

        $onegroup = execution_observation_ledger::normalize_touched_objects([
            $this->group('mod_booking:option', 'updated', range(1, $cap + 1)),
        ]);
        $this->assertCount($cap, $onegroup['groups'][0]['ids']);
        $this->assertFalse($onegroup['complete']);

        $twogroups = execution_observation_ledger::normalize_touched_objects([
            $this->group('mod_booking:option', 'updated', range(1, $cap - 100)),
            $this->group('mod_booking:option', 'created', range(1001, 1300)),
        ]);
        $this->assertCount($cap - 100, $twogroups['groups'][0]['ids']);
        $this->assertCount(100, $twogroups['groups'][1]['ids']);
        $this->assertFalse($twogroups['complete']);

        $atcap = execution_observation_ledger::normalize_touched_objects([
            $this->group('mod_booking:option', 'updated', range(1, $cap)),
        ]);
        $this->assertTrue($atcap['complete'], 'exactly the cap is still complete');

        $ledger = new execution_observation_ledger($store);
        $ledger->append_from_results($threadid, [
            ['skill' => 'mod_booking.bulk_update_options', 'status' => 'executed', 'observation_full' => 'Options updated.'],
        ], ['run_id' => 1, execution_observation_ledger::RESULT_TOUCHED_OBJECTS => [0 => $onegroup]]);

        $read = $ledger->get_touched_ids($threadid, 'mod_booking:option', 'updated');
        $this->assertCount($cap, $read['ids']);
        $this->assertFalse($read['complete']);
        $this->assertFalse(
            $ledger->get_touched_ids($threadid, 'core:course_module', 'created')['complete'],
            'a cut entry may have lost ids of any kind'
        );
    }

    /**
     * A ledger at its cap of entries may have dropped older ones: the reader says so.
     */
    public function test_a_full_ledger_reports_an_incomplete_list(): void {
        [$store, $threadid] = $this->thread();
        $entries = [];
        for ($i = 1; $i <= 100; $i++) {
            $entries[] = [
                'thread_id' => $threadid,
                'run_id' => $i,
                'skill' => 'mod_booking.create_option',
                'status' => 'executed',
                'input' => [],
                'observation_canonical' => 'Option ' . $i . ' created.',
                'observation_full' => 'Option ' . $i . ' created.',
                'touched_objects' => [$this->group('mod_booking:option', 'created', [$i])],
                'touched_complete' => true,
                'created_at' => time(),
            ];
        }
        $ledger = new execution_observation_ledger($store);

        $store->set_thread_metadata_value($threadid, self::LEDGER_KEY, array_slice($entries, 0, 99));
        $this->assertTrue($ledger->get_touched_ids($threadid, 'mod_booking:option', 'created')['complete']);

        $store->set_thread_metadata_value($threadid, self::LEDGER_KEY, $entries);
        $read = $ledger->get_touched_ids($threadid, 'mod_booking:option', 'created');
        $this->assertCount(100, $read['ids']);
        $this->assertFalse($read['complete']);
    }

    /**
     * The feedback hands the declaration on beside the filtered results, never inside them: the filtered results
     * go to the client, into the run record and into the synchronizer's input.
     */
    public function test_the_declaration_travels_beside_the_filtered_results(): void {
        [$store, $threadid] = $this->thread();
        $declaration = [$this->group('core:course_module', 'created', [812, 813])];
        $results = [
            'not a result',
            ['skill' => 'mod_booking.search_options', 'status' => 'executed', 'detail' => 'Found.', 'observation_full' => 'Found.'],
            ['skill' => 'course.scaffold_course_content', 'status' => 'executed', 'detail' => 'Done.',
                'observation_full' => 'Done.', 'touched_objects' => $declaration],
        ];

        $feedback = (new execution_feedback_service($store))
            ->build_completion_feedback($threadid, 0, (int)get_admin()->id, [], $results);

        $this->assertCount(2, $feedback['results'], 'the entry that is no result is skipped');
        foreach ($feedback['results'] as $entry) {
            $this->assertArrayNotHasKey('touched_objects', $entry);
        }
        $this->assertStringNotContainsString('touched_objects', (string)json_encode($feedback['results']));
        $this->assertSame(
            [1 => ['groups' => $declaration, 'complete' => true]],
            $feedback[execution_observation_ledger::RESULT_TOUCHED_OBJECTS],
            'keyed like the filtered results, so that the ledger finds the entry it belongs to'
        );
    }

    /**
     * The context the model gets is the same, character by character, with and without stored declarations.
     *
     * Chris, 30.11.2026: the data a conversation keeps must be looked up when needed, not carried in every prompt.
     */
    public function test_the_model_context_is_the_same_with_and_without_declarations(): void {
        global $DB;
        [$store, $threadid, $ctxid] = $this->thread();
        $t0 = time() - 300;
        foreach ([0, 10] as $offset) {
            $id = $store->add_message($threadid, 'user', 'message at ' . $offset);
            $DB->set_field('bx_agent_ai_messages', 'timecreated', $t0 + $offset, ['id' => $id]);
        }
        $entries = [];
        $steps = [[3, 'course.scaffold_course_content', 'Content created.'], [13, 'mod_booking.create_option', 'Option created.']];
        foreach ($steps as $row) {
            $entries[] = [
                'thread_id' => $threadid,
                'run_id' => $row[0],
                'skill' => $row[1],
                'status' => 'executed',
                'input' => ['topic' => 'Silk Road'],
                'observation_canonical' => $row[2],
                'observation_full' => $row[2],
                'created_at' => $t0 + $row[0],
            ];
        }
        $builder = new runtime_context_block_builder(
            $store,
            new completed_command_history_service($store),
            new planner_catalog_service(new assistant_state_guidance_service())
        );
        $ledger = new execution_observation_ledger($store);
        $context = function () use ($builder, $ledger, $threadid, $ctxid): array {
            $blocks = $builder->build($threadid, $ctxid, orchestrator::PHASE_SELECTION);
            // The line with the current time changes from one call to the next and is no part of the comparison.
            $volatile = preg_replace('/^now_iso: .*$/m', 'now_iso: -', (string)$blocks['volatile']);
            return [(string)$blocks['stable'], $volatile, $ledger->get_recent_for_runtime($threadid, 12, true)];
        };

        $store->set_thread_metadata_value($threadid, self::LEDGER_KEY, $entries);
        // The first build mints the token of the requester's name, and the builds after it name that token in a
        // notice of their own. It is left out of the comparison, so that both sides start from the same state.
        $context();
        $without = $context();

        $entries[0]['touched_objects'] = [$this->group('core:course_module', 'created', [812, 813, 814])];
        $entries[0]['touched_complete'] = true;
        $entries[1]['touched_objects'] = [$this->group('mod_booking:option', 'created', [2225])];
        $entries[1]['touched_complete'] = false;
        $store->set_thread_metadata_value($threadid, self::LEDGER_KEY, $entries);
        $with = $context();

        $this->assertStringContainsString('Content created.', $without[1], 'Precondition: the ledger rows are in the block.');
        $this->assertSame([812, 813, 814], $ledger->get_touched_ids($threadid, 'core:course_module', 'created')['ids']);
        $this->assertStringNotContainsString('touched_', $with[0] . $with[1]);
        $this->assertSame($without[0], $with[0], 'the stable block');
        $this->assertSame($without[1], $with[1], 'the volatile block');
        $this->assertSame($without[2], $with[2], 'the rows the ledger hands to the model context');
    }

    /**
     * The MCP path hands a skill's raw result to its client; the declaration is held back there.
     */
    public function test_the_mcp_client_does_not_get_the_declaration(): void {
        $service = (new \ReflectionClass(mcp_execution_service::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(mcp_execution_service::class, 'build_mcp_result');
        $method->setAccessible(true);

        $result = $method->invoke($service, [
            'status' => 'executed',
            'detail' => 'Course content created.',
            'resultid' => 5,
            'observation_full' => 'Course content created.',
            'produced_outputs' => ['courseid' => 5, 'chapters' => 3],
            'touched_objects' => [$this->group('core:course_module', 'created', [812, 813])],
        ]);

        $this->assertFalse($result['isError']);
        $this->assertArrayNotHasKey('touched_objects', $result['structuredContent']);
        $this->assertSame(5, $result['structuredContent']['resultid'], 'the rest of the result goes on as before');
        $this->assertArrayHasKey('produced_outputs', $result['structuredContent']);
    }
}
