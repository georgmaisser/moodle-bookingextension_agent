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
 * A series the construction lists in one command runs through the queue as real commands, one card after the other.
 *
 * @package   bookingextension_agent
 * @category  test
 * @copyright 2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use bookingextension_agent\local\wizard\interpreter;
use bookingextension_agent\local\wizard\queue\queue_manager;
use bookingextension_agent\local\wizard\skill_registry;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/abstract_agent_testcase.php');
require_once(__DIR__ . '/scripted_llm_trait.php');

/**
 * Until 03.12.2026 a series of separately bookable events was the first event as a command plus planned steps, which
 * carry an intent only: the planner derived every later step again and built the first title a second time, took a
 * date of another step or stopped at a duplicate of the option the conversation had just created (6 of 24 series
 * right in run t41, Wunderbyte-GmbH/Wunderbyte-GmbH#2762). Pinned here, with a scripted planner:
 * - a command that lists its events becomes one command per event before it is validated, and the queue chains them;
 * - planned steps for the same work are not staged as placeholders beside the real commands;
 * - a confirmed step offers the next command of the series as it is, without a planner call in between, with a card
 *   that describes that next command;
 * - an answer that lacks one closing bracket is read all the same.
 *
 * @group bookingextension_agent
 * @group bookingextension_agent_agent
 * @covers \bookingextension_agent\local\wizard\interpreter
 * @covers \bookingextension_agent\local\wizard\services\decision\agent_decision_service
 * @covers \bookingextension_agent\local\wizard\services\confirm_run_service
 */
final class series_of_listed_events_test extends abstract_agent_testcase {
    use scripted_llm_trait;

    /**
     * Provider and capabilities for a scripted conversation.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->enforcegeneratetextassertion = false;
        $this->grant_agent_capabilities_to_editingteacher();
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
     * The parameters of a command that lists three events of the week after next, each with its own title.
     *
     * @return array
     */
    private function listing_parameters(): array {
        $monday = strtotime('next monday 10:00') + WEEKSECS;
        $entries = [];
        foreach ([0, 1, 2] as $i) {
            $start = $monday + $i * DAYSECS;
            $entries[] = [
                'text' => 'Series event ' . ($i + 1),
                'coursestarttime' => date('Y-m-d\TH:i:s', $start),
                'courseendtime' => date('Y-m-d\TH:i:s', $start + 2 * HOURSECS),
            ];
        }
        return ['text' => 'Series event', 'maxanswers' => 20, 'separate_options' => $entries];
    }

    /**
     * The real commands and the placeholders of a thread's queue.
     *
     * @param queue_manager $queuesvc
     * @param int $threadid
     * @return array[] [commands, placeholders]
     */
    private function queue_split(queue_manager $queuesvc, int $threadid): array {
        $commands = [];
        $placeholders = [];
        foreach ($queuesvc->get_queue_items($threadid) as $item) {
            if ((string)($item['skill'] ?? '') === '__placeholder__') {
                $placeholders[] = $item;
            } else {
                $commands[] = $item;
            }
        }
        return [$commands, $placeholders];
    }

    /**
     * How many planner calls (selector or constructor) the scripted provider answered.
     *
     * @return int
     */
    private function planner_calls(): int {
        return count(array_filter($this->scriptedactions, static fn(array $a): bool => in_array($a[0], ['S', 'C'], true)));
    }

    /**
     * One answer with a list: three chained commands, no placeholders, and a confirmation runs one step at a time.
     */
    public function test_a_listed_series_is_three_commands_and_three_cards(): void {
        global $DB;
        $this->setUser($this->teacher);
        // The selector plans the later events as steps all the same, as it did in the runs before the change.
        $this->install_scripted_planner([
            $this->selector_skill_call(
                'mod_booking.create_option',
                ['create option for Tuesday', 'create option for Wednesday'],
                ''
            ),
            $this->constructor_confirmation_request('mod_booking.create_option', $this->listing_parameters()),
        ]);
        [$store, $runtime, $threadid] = $this->build_runtime();
        $threadid = (int)$threadid;
        $queuesvc = new queue_manager($store);

        $result = $this->chat('Three events, each one bookable on its own', $threadid, $store, $runtime);

        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode($result));
        [$commands, $placeholders] = $this->queue_split($queuesvc, $threadid);
        $this->assertSame([], $placeholders, 'The events are real commands: nothing of them is planned as an intent.');
        $this->assertCount(3, $commands);
        foreach ($commands as $i => $item) {
            $this->assertSame('mod_booking.create_option', (string)$item['skill']);
            $this->assertSame('Series event ' . ($i + 1), (string)$item['input']['text']);
            $this->assertCount(1, (array)$item['input']['optiondates']);
            $this->assertArrayNotHasKey('separate_options', (array)$item['input']);
            $this->assertSame(
                $i === 0 ? [] : [(string)$commands[$i - 1]['queue_item_id']],
                array_values((array)($item['depends_on'] ?? [])),
                'Each command waits for the one before it.'
            );
        }
        $pending = (array)$store->get_pending_intent($threadid);
        $this->assertSame(
            array_column($commands, 'queue_item_id'),
            array_values(array_map('strval', (array)($pending['queue_item_ids'] ?? []))),
            'The card covers the whole series.'
        );

        // Step 1: confirmed, executed, and the second command is offered as it is.
        $this->scriptedactions = [];
        $second = $this->confirm_pending_result($result, $threadid, $store);
        $this->assertSame(0, $this->planner_calls(), 'No planner call between two cards of a series.');
        $this->assertSame('confirmation_request', (string)($second['response_type'] ?? ''), json_encode($second));
        $this->assertSame((string)$commands[1]['queue_item_id'], (string)($second['queueitemid'] ?? ''));
        $this->assertStringContainsString('Series event 2', (string)($second['message'] ?? ''));
        $this->assertStringNotContainsString('Series event 3', (string)($second['message'] ?? ''));
        $this->assertStringNotContainsString('id=', (string)($second['message'] ?? ''), 'The card is no executor line.');
        $this->assertSame(1, $DB->count_records_select(
            'booking_options',
            'bookingid = :b AND ' . $DB->sql_like('text', ':t'),
            ['b' => (int)$this->booking->id, 't' => 'Series event %']
        ));

        // Step 2 and step 3.
        $third = $this->confirm_pending_result($second, $threadid, $store);
        $this->assertSame('confirmation_request', (string)($third['response_type'] ?? ''), json_encode($third));
        $this->assertSame((string)$commands[2]['queue_item_id'], (string)($third['queueitemid'] ?? ''));
        $this->assertStringContainsString('Series event 3', (string)($third['message'] ?? ''));
        $this->assertSame(0, $this->planner_calls());
        $last = $this->confirm_pending_result($third, $threadid, $store);
        $this->assertNotSame('confirmation_request', (string)($last['response_type'] ?? ''), json_encode($last));

        $titles = $DB->get_fieldset_select(
            'booking_options',
            'text',
            'bookingid = :b AND ' . $DB->sql_like('text', ':t'),
            ['b' => (int)$this->booking->id, 't' => 'Series event %']
        );
        sort($titles);
        $this->assertSame(['Series event 1', 'Series event 2', 'Series event 3'], $titles);
        [, $placeholders] = $this->queue_split($queuesvc, $threadid);
        $this->assertSame([], $placeholders);
    }

    /**
     * Planned steps beside ONE command are staged as before: the plan of other work is untouched.
     */
    public function test_planned_steps_beside_one_command_stay_placeholders(): void {
        $this->setUser($this->teacher);
        $this->install_scripted_planner([
            $this->selector_skill_call('mod_booking.create_option', ['send the invitations'], ''),
            $this->constructor_confirmation_request('mod_booking.create_option', ['text' => 'A single event']),
        ]);
        [$store, $runtime, $threadid] = $this->build_runtime();
        $queuesvc = new queue_manager($store);

        $result = $this->chat('One event, then send the invitations', (int)$threadid, $store, $runtime);

        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode($result));
        [$commands, $placeholders] = $this->queue_split($queuesvc, (int)$threadid);
        $this->assertCount(1, $commands);
        $this->assertSame(['send the invitations'], array_map(
            static fn(array $item): string => (string)$item['input']['intent'],
            $placeholders
        ));
    }

    /**
     * A planned step that names another skill is other work, not one more event of the list: it stays owed beside
     * the listed commands. The planned steps of the list's own kind are still not staged a second time.
     *
     * Thread 18947 (Praxissuite m13, 15.12.2026): five options with "X ist trainer". The selector planned
     * update_option_trainer behind create_option, the construction left the trainer to that step, and the step was
     * not staged because five commands came for one planned step. The options stayed without the trainer.
     */
    public function test_a_planned_step_of_another_skill_stays_beside_a_listed_series(): void {
        $this->setUser($this->teacher);
        $this->install_scripted_planner([
            $this->selector_skill_call(
                'mod_booking.create_option',
                ['create option for Tuesday', 'update_option_trainer', 'mod_booking.book_users'],
                ''
            ),
            $this->constructor_confirmation_request('mod_booking.create_option', $this->listing_parameters()),
        ]);
        [$store, $runtime, $threadid] = $this->build_runtime();
        $queuesvc = new queue_manager($store);

        $result = $this->chat('Three events, each bookable on its own, with a trainer', (int)$threadid, $store, $runtime);

        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode($result));
        [$commands, $placeholders] = $this->queue_split($queuesvc, (int)$threadid);
        $this->assertCount(3, $commands, 'The list is three real commands.');
        $this->assertSame(['update_option_trainer', 'mod_booking.book_users'], array_map(
            static fn(array $item): string => (string)$item['input']['intent'],
            $placeholders
        ), 'The steps of other skills are owed; the events of the list are not planned a second time.');
    }

    /**
     * A planned step that names the skill of the list itself is one more of its commands and is not staged; neither
     * is a step in free words. Only the name of another skill marks other work.
     */
    public function test_a_planned_step_of_the_lists_own_skill_is_not_staged(): void {
        $this->setUser($this->teacher);
        $this->install_scripted_planner([
            $this->selector_skill_call(
                'mod_booking.create_option',
                ['create_option', 'mod_booking.create_option', 'then tell them'],
                ''
            ),
            $this->constructor_confirmation_request('mod_booking.create_option', $this->listing_parameters()),
        ]);
        [$store, $runtime, $threadid] = $this->build_runtime();
        $queuesvc = new queue_manager($store);

        $result = $this->chat('Three events, each bookable on its own', (int)$threadid, $store, $runtime);

        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode($result));
        [$commands, $placeholders] = $this->queue_split($queuesvc, (int)$threadid);
        $this->assertCount(3, $commands);
        $this->assertSame([], $placeholders);
    }

    /**
     * An answer whose command lacks its closing bracket is read: the list still becomes three commands.
     */
    public function test_an_answer_with_a_missing_bracket_is_read(): void {
        $this->setUser($this->teacher);
        $answer = $this->constructor_confirmation_request('mod_booking.create_option', $this->listing_parameters());
        // The shape of thread 16530: "...}],...": the parameters are closed, the command is not.
        $this->assertStringEndsWith('}}]}', $answer);
        $broken = substr($answer, 0, -4) . '}]}';
        $this->assertNull(json_decode($broken, true));
        $this->install_scripted_planner([
            $this->selector_skill_call('mod_booking.create_option', [], ''),
            $broken,
        ]);
        [$store, $runtime, $threadid] = $this->build_runtime();
        $queuesvc = new queue_manager($store);

        $result = $this->chat('Three events, each one bookable on its own', (int)$threadid, $store, $runtime);

        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode($result));
        [$commands] = $this->queue_split($queuesvc, (int)$threadid);
        $this->assertCount(3, $commands);
    }

    /**
     * Only missing closing brackets are added; what cannot be told is left alone.
     *
     * @dataProvider bracket_provider
     * @param string $json
     * @param string|null $expected
     */
    public function test_only_missing_closing_brackets_are_added(string $json, ?string $expected): void {
        $interpreter = new interpreter(skill_registry::make_default());
        $method = new \ReflectionMethod($interpreter, 'balance_json_brackets');
        $method->setAccessible(true);
        $this->assertSame($expected, $method->invoke($interpreter, $json));
    }

    /**
     * Texts with and without a repair.
     *
     * @return array[]
     */
    public static function bracket_provider(): array {
        return [
            'a command not closed before its array ends' => [
                '{"commands":[{"skill":"x","parameters":{"a":[{"t":"1"}],"q":"s"}],"message":"m"}',
                '{"commands":[{"skill":"x","parameters":{"a":[{"t":"1"}],"q":"s"}}],"message":"m"}',
            ],
            'brackets inside a string are text' => [
                '{"message":"a ] } \\" b","list":[1,2}',
                '{"message":"a ] } \\" b","list":[1,2]}',
            ],
            'the end closes what is open' => ['{"a":{"b":2}', '{"a":{"b":2}}'],
            'nothing missing' => ['{"a":[1,{"b":2}]}', null],
            'a closing bracket too many' => ['{"a":1}]', null],
            'an unfinished string' => ['{"a":"open', null],
        ];
    }

    /**
     * A listed event that exists already is not staged again, and the card says which one was left out.
     */
    public function test_a_listed_event_that_exists_is_left_out_and_named(): void {
        $this->setUser($this->teacher);
        $parameters = $this->listing_parameters();
        $contextid = $this->booking_contextid();
        $userid = (int)$this->teacher->id;

        // The first event of the list exists before the request: created by the skill itself.
        $skill = skill_registry::make_default()->get_skill('mod_booking.create_option');
        $this->assertNotNull($skill);
        $first = $parameters['separate_options'][0];
        $dto = $skill->preflight([
            'text' => $first['text'],
            'maxanswers' => 20,
            'optiondates' => [['coursestarttime' => $first['coursestarttime'], 'courseendtime' => $first['courseendtime']]],
        ], $contextid, $userid);
        $this->assertContains((string)$dto->status, ['pass', 'soft_block'], json_encode($dto->issues));
        $created = $skill->execute((array)$dto->preparedinput, $contextid, $userid);
        $this->assertSame('executed', (string)($created['status'] ?? ''), (string)($created['detail'] ?? ''));

        $this->install_scripted_planner([
            $this->selector_skill_call('mod_booking.create_option', [], ''),
            $this->constructor_confirmation_request('mod_booking.create_option', $parameters),
        ]);
        [$store, $runtime, $threadid] = $this->build_runtime();
        $queuesvc = new queue_manager($store);

        $result = $this->chat('The whole series, three events', (int)$threadid, $store, $runtime);

        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode($result));
        [$commands] = $this->queue_split($queuesvc, (int)$threadid);
        $this->assertSame(
            ['Series event 2', 'Series event 3'],
            array_map(static fn(array $item): string => (string)$item['input']['text'], $commands),
            'Only the events that do not exist yet are staged, with the dates the list gave them.'
        );
        $this->assertSame(
            (string)$parameters['separate_options'][1]['coursestarttime'],
            (string)$commands[0]['input']['optiondates'][0]['coursestarttime']
        );
        $message = (string)($result['message'] ?? '');
        $this->assertStringContainsString('Already there and left as it is: Series event 1.', $message);
        $this->assertStringContainsString('Series event 2', $message);
    }
}
