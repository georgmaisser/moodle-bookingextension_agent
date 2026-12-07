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
 * The answer to a question that offers a choice goes into the command the question was about.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use bookingextension_agent\local\wizard\agent_runtime;
use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\interpreter;
use bookingextension_agent\local\wizard\orchestrator;
use bookingextension_agent\local\wizard\services\security\authorization_service;
use bookingextension_agent\local\wizard\skill_registry;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/abstract_agent_testcase.php');
require_once(__DIR__ . '/scripted_llm_trait.php');

/**
 * Praxissuite rows D4-b and D3-a, threads 17087 and 17071 (run m11): asked from the dashboard, a booking skill has
 * no booking activity and asks which one is meant. The user names it. Until now the next turn planned from scratch
 * and the construction rebuilt the command from the latest message: `{query: "Yoga"}` became `{activityquery: "ai"}`
 * and the search word was gone (measured without a model over the runs m8 to m11: 46 conversations repeat the
 * command, D4-b 11 of 12, D3-a 9 of 12). The engine now keeps the command a question with a choice was about and
 * writes the chosen value into the field the skill named. No planner call builds that command a second time.
 *
 * @group bookingextension_agent
 * @group bookingextension_agent_agent
 * @covers \bookingextension_agent\local\wizard\orchestrator
 * @covers \bookingextension_agent\local\wizard\agent_runtime
 * @covers \bookingextension_agent\local\wizard\services\clarification_answer_service
 * @covers \bookingextension_agent\local\wizard\services\decision\agent_decision_service
 */
final class clarification_answer_continues_command_test extends abstract_agent_testcase {
    use scripted_llm_trait;

    /** The read-only skill of the measured rows. */
    private const SEARCH = 'mod_booking.search_options';

    /** @var \stdClass The second booking activity of the site. */
    private \stdClass $second;

    /**
     * Provider, a site-wide role for the teacher (the request comes from the dashboard) and two booking activities.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->enforcegeneratetextassertion = false;
        $roles = get_archetype_roles('editingteacher');
        role_assign((int)reset($roles)->id, (int)$this->teacher->id, (int)\context_system::instance()->id);
        accesslib_clear_all_caches(true);
        $this->register_live_wunderbyte_provider(
            'test-dummy-key-not-used',
            'test-model',
            'test-model',
            'test-embedding',
            'https://llm.wunderbyte.at/v1/chat/completions',
            'https://llm.wunderbyte.at/v1/embeddings'
        );
        $this->second = $this->getDataGenerator()->create_module('booking', [
            'course' => $this->course->id,
            'name' => 'Sportprogramm',
            'eventtype' => 'Webinar',
            'bookingmanager' => 'admin',
        ]);
        $this->create_option('Yoga im Park');
        $this->create_option('Töpfern am Abend');
        $this->setUser($this->teacher);
        $_POST['sesskey'] = sesskey();
    }

    /**
     * Release the scripted planner.
     */
    protected function tearDown(): void {
        $this->clear_scripted_planner();
        parent::tearDown();
    }

    /**
     * A conversation that starts on the dashboard (system context).
     *
     * @return array{0: conversation_store, 1: agent_runtime, 2: int, 3: int} Store, runtime, thread id, context id.
     */
    private function dashboard_conversation(): array {
        $store = new conversation_store();
        $registry = skill_registry::make_default();
        $runtime = new agent_runtime(
            $registry,
            new orchestrator($registry, new interpreter($registry), $store),
            $store,
            new authorization_service()
        );
        $contextid = (int)\context_system::instance()->id;
        $threadid = (int)$store->create_fresh_thread((int)$this->teacher->id, $contextid)->id;
        $this->trackedllmthreadids[] = $threadid;
        return [$store, $runtime, $threadid, $contextid];
    }

    /**
     * One user turn of that conversation.
     *
     * @param string $message
     * @param array $conversation Result of dashboard_conversation().
     * @return array The runtime's result.
     */
    private function say(string $message, array $conversation): array {
        [$store, $runtime, $threadid, $contextid] = $conversation;
        $store->add_message($threadid, 'user', $message);
        return $runtime->run_loop($threadid, $contextid, (int)$this->teacher->id);
    }

    /**
     * The inputs of the commands that ran in a turn, in order.
     *
     * @param array $result
     * @param string $skill
     * @return array[]
     */
    private static function executed_inputs(array $result, string $skill): array {
        $inputs = [];
        $steps = (array)($result['loop_results'] ?? []);
        $steps[] = ['results' => (array)($result['results'] ?? [])];
        foreach ($steps as $step) {
            foreach ((array)($step['results'] ?? []) as $entry) {
                if (is_array($entry) && (string)($entry['skill'] ?? '') === $skill && isset($entry['executed_input'])) {
                    $inputs[] = (array)$entry['executed_input'];
                }
            }
        }
        return $inputs;
    }

    /**
     * The first turn of the measured rows: a search from the dashboard ends as the question for the activity.
     *
     * @param array $conversation
     * @return array The result of the turn.
     */
    private function ask_for_yoga(array $conversation): array {
        $result = $this->say('Wie ausgelastet sind die Angebote mit Yoga?', $conversation);
        $this->assertSame('clarification', (string)($result['response_type'] ?? ''), json_encode($result['issue_codes'] ?? []));
        // The reply text is the scripted synchronizer's here; the question is told by its issue code.
        $this->assertContains('RECOVERABLE_INPUT_ERROR', (array)($result['issue_codes'] ?? []));
        return $result;
    }

    /**
     * The named activity is written into the kept command: the search word of the first message is still there,
     * and the planner is not asked to build the command again.
     */
    public function test_the_named_activity_goes_into_the_kept_command(): void {
        $conversation = $this->dashboard_conversation();
        // Turn 2 is scripted with what the model did in thread 17087: it would rebuild the command without the word.
        $this->install_phase_scripted_planner(
            [$this->selector_skill_call(self::SEARCH), $this->selector_skill_call(self::SEARCH)],
            [
                $this->constructor_skill_call(self::SEARCH, ['query' => 'Yoga']),
                $this->constructor_skill_call(self::SEARCH, ['activityquery' => 'Agent Test Booking']),
            ]
        );
        $this->ask_for_yoga($conversation);
        $this->assertSame('SC', $this->scripted_phase_sequence());

        $result = $this->say('Agent Test Booking', $conversation);

        $inputs = self::executed_inputs($result, self::SEARCH);
        $this->assertNotEmpty($inputs, 'the search ran: ' . json_encode($result['issue_codes'] ?? []));
        $this->assertSame('Yoga', (string)($inputs[0]['query'] ?? ''), 'the search word of the first message is kept');
        $this->assertSame((int)$this->booking->cmid, (int)($inputs[0]['cmid'] ?? 0), 'the answer is the activity');
        $this->assertArrayNotHasKey('activityquery', $inputs[0], 'the command is the kept one, not a rebuilt one');
    }

    /**
     * No phase of the planner runs before the kept command: the selector is asked only after its result is there.
     */
    public function test_the_kept_command_runs_without_a_planner_call(): void {
        $conversation = $this->dashboard_conversation();
        $this->install_phase_scripted_planner(
            [$this->selector_skill_call(self::SEARCH)],
            [$this->constructor_skill_call(self::SEARCH, ['query' => 'Yoga'])]
        );
        $this->ask_for_yoga($conversation);
        $this->assertSame('SC', $this->scripted_phase_sequence());

        $result = $this->say('Agent Test Booking', $conversation);

        $this->assertCount(1, self::executed_inputs($result, self::SEARCH), 'the search ran once');
        $this->assertSame('SCS', $this->scripted_phase_sequence(), 'one selector call after the result, no construction');
    }

    /**
     * Case, surrounding blanks, quotes and a closing full stop do not matter; the number the question showed works too.
     *
     * @dataProvider answer_provider
     * @param string $answer
     */
    public function test_the_answer_is_matched_as_the_offered_label_or_number(string $answer): void {
        $conversation = $this->dashboard_conversation();
        $this->install_phase_scripted_planner(
            [$this->selector_skill_call(self::SEARCH)],
            [$this->constructor_skill_call(self::SEARCH, ['query' => 'Yoga'])]
        );
        $this->ask_for_yoga($conversation);

        $answer = str_replace('{cmid}', (string)(int)$this->booking->cmid, $answer);
        $result = $this->say($answer, $conversation);

        $inputs = self::executed_inputs($result, self::SEARCH);
        $this->assertNotEmpty($inputs, 'the search ran for "' . $answer . '"');
        $this->assertSame('Yoga', (string)($inputs[0]['query'] ?? ''));
        $this->assertSame((int)$this->booking->cmid, (int)($inputs[0]['cmid'] ?? 0));
    }

    /**
     * Answers that name the offered activity.
     *
     * @return array[]
     */
    public static function answer_provider(): array {
        return [
            'lower case' => ['agent test booking'],
            'blanks and a full stop' => ['  Agent Test Booking. '],
            'in quotes' => ['"Agent Test Booking"'],
            'the number' => ['{cmid}'],
        ];
    }

    /**
     * An answer that is no offered choice goes the way it went before: the planner reads it.
     */
    public function test_another_answer_is_left_to_the_planner(): void {
        $conversation = $this->dashboard_conversation();
        $this->install_phase_scripted_planner(
            [$this->selector_skill_call(self::SEARCH)],
            [$this->constructor_skill_call(self::SEARCH, ['query' => 'Yoga'])],
            'Welche Aktivität meinen Sie?'
        );
        $this->ask_for_yoga($conversation);

        $result = $this->say('Ach, vergiss es. Welche Kurse gibt es denn?', $conversation);

        $this->assertSame('SCS', $this->scripted_phase_sequence(), 'the selector reads the answer');
        $this->assertEmpty(self::executed_inputs($result, self::SEARCH), 'nothing ran from the kept command');
    }

    /**
     * Two offered activities carry the same name: the name alone chooses none of them.
     */
    public function test_a_label_that_two_choices_share_chooses_nothing(): void {
        global $DB;
        $DB->set_field('booking', 'name', 'Agent Test Booking', ['id' => (int)$this->second->id]);
        rebuild_course_cache((int)$this->course->id, true);
        $conversation = $this->dashboard_conversation();
        $this->install_phase_scripted_planner(
            [$this->selector_skill_call(self::SEARCH)],
            [$this->constructor_skill_call(self::SEARCH, ['query' => 'Yoga'])],
            'Welche der beiden?'
        );
        $result = $this->say('Wie ausgelastet sind die Angebote mit Yoga?', $conversation);
        $this->assertSame('clarification', (string)($result['response_type'] ?? ''));

        $result = $this->say('Agent Test Booking', $conversation);

        $this->assertSame('SCS', $this->scripted_phase_sequence(), 'the selector reads the answer');
        $this->assertEmpty(self::executed_inputs($result, self::SEARCH));
    }

    /**
     * The kept command is used once: it is gone after the answer, and a turn that ends otherwise drops it as well.
     */
    public function test_the_kept_command_ends_with_its_question(): void {
        $conversation = $this->dashboard_conversation();
        [$store, , $threadid] = $conversation;
        $this->install_phase_scripted_planner(
            [$this->selector_skill_call(self::SEARCH)],
            [$this->constructor_skill_call(self::SEARCH, ['query' => 'Yoga'])]
        );
        $this->ask_for_yoga($conversation);
        $kept = json_decode((string)$store->get_thread_metadata_value($threadid, 'clarification_pending_command'), true);
        $this->assertSame(self::SEARCH, (string)($kept['skill'] ?? ''), 'the command is kept with the open question');
        $this->assertSame(['query' => 'Yoga'], (array)($kept['input'] ?? []), 'as the planner built it');
        $this->assertSame('cmid', (string)($kept['field'] ?? ''));

        $this->say('Sportprogramm', $conversation);

        $this->assertSame('', trim((string)$store->get_thread_metadata_value($threadid, 'clarification_pending_command')));

        // A second conversation: the question is open, the user moves on, the turn ends without a question.
        $other = $this->dashboard_conversation();
        [$otherstore, , $otherthreadid] = $other;
        $this->install_phase_scripted_planner(
            [$this->selector_skill_call(self::SEARCH), $this->planner_sufficient('Gern.')],
            [$this->constructor_skill_call(self::SEARCH, ['query' => 'Yoga'])]
        );
        $this->ask_for_yoga($other);
        $this->say('Danke, das reicht mir.', $other);
        $this->assertSame(
            '',
            trim((string)$otherstore->get_thread_metadata_value($otherthreadid, 'clarification_pending_command'))
        );
    }

    /**
     * The limit of this change: for a command that changes something the engine itself asks for the activity
     * (CONTEXT_TARGET_UNRESOLVED, preflight_pipeline). That question keeps no command and its answer is planned as
     * before.
     */
    public function test_a_changing_command_is_planned_as_before(): void {
        global $DB;
        $conversation = $this->dashboard_conversation();
        [$store, , $threadid] = $conversation;
        $skill = 'mod_booking.create_option';
        $this->install_phase_scripted_planner(
            [$this->selector_skill_call($skill)],
            [$this->constructor_confirmation_request($skill, ['text' => 'Aquarellkurs'])]
        );
        $result = $this->say('Lege eine Buchungsoption Aquarellkurs an.', $conversation);
        $this->assertSame('clarification', (string)($result['response_type'] ?? ''), json_encode($result['issue_codes'] ?? []));
        $this->assertSame('', trim((string)$store->get_thread_metadata_value($threadid, 'clarification_pending_command')));

        $this->say('Sportprogramm', $conversation);

        $this->assertSame('SCS', $this->scripted_phase_sequence(), 'the selector reads the answer');
        $this->assertSame(0, (int)$DB->count_records('booking_options', ['text' => 'Aquarellkurs']));
    }
}
