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
 * An open clarification keeps what it was about as values, when the runtime flag is on.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use advanced_testcase;
use bookingextension_agent\local\wizard\agent_runtime;
use bookingextension_agent\local\wizard\config\runtime_feature_flags;
use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\interpreter;
use bookingextension_agent\local\wizard\orchestrator;
use bookingextension_agent\local\wizard\skill_registry;
use bookingextension_agent\local\wizard\services\orchestrator_prompt_profile_service;
use bookingextension_agent\local\wizard\services\phase_prompt_bundle_builder;
use bookingextension_agent\local\wizard\services\planner_phase_service;
use bookingextension_agent\local\wizard\services\security\authorization_service;

/**
 * An open clarification keeps what it was about as values, when the runtime flag is on (Wunderbyte-GmbH#2898, stage 3).
 *
 * Praxissuite rows B6 and B7 (#2885, #2889): a question named an existing option by its id, and the answer in the
 * next turn was read as a search text and hit another option; details of the first sentence were gone after a
 * question. The engine knew both at the moment of the question - the candidates of the preflight issue and the
 * constructed command - and kept only the text of the question for the next turn. With the flag
 * pending_clarification_details the record of the open clarification also holds the choices and the parameters
 * of the attempted command, the selector sees the choices and the constructor of the same skill sees both, masked
 * like every observation. Without the flag nothing is stored and no prompt changes: it adds context to a prompt,
 * and whether that helps is measured before it stays.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \bookingextension_agent\local\wizard\agent_runtime
 * @covers     \bookingextension_agent\local\wizard\services\phase_prompt_bundle_builder
 * @covers     \bookingextension_agent\local\wizard\services\planner_phase_service
 */
final class pending_clarification_details_test extends advanced_testcase {
    /**
     * Skip when mod_booking is not installed (generated local_wizard plugin).
     */
    protected function setUp(): void {
        \bookingextension_agent\local\wizard\testing\mod_booking_dependency::require_installed();
        parent::setUp();
    }

    /**
     * A turn that ended as the duplicate question of create_option, as the decision service returns it.
     *
     * @param int $candidates How many choices the question offers.
     * @return array
     */
    private function duplicate_question(int $candidates = 2): array {
        $offered = [
            ['id' => 'update', 'label' => 'Update the existing option "Yoga im Park" (id=2225)'],
            ['id' => 'create', 'label' => 'Create a second option with the same title'],
        ];
        for ($i = 3; $i <= $candidates; $i++) {
            $offered[] = ['id' => 'extra' . $i, 'label' => str_repeat('Long label ', 30)];
        }
        return [
            'response_type' => 'clarification',
            'message' => 'An option "Yoga im Park" exists already (id=2225). Update it or create a second one?',
            'issue_codes' => ['DUPLICATE_TITLE_CONFIRM_REQUIRED', 'PREFLIGHT_CHOICES_OFFERED'],
            'attempted_skills' => ['mod_booking.create_option'],
            'offered_choices' => [['message' => 'Exists already.', 'field' => 'duplicate', 'candidates' => $offered]],
            'planner_result' => ['parameter_construction' => ['commands' => [[
                'skill' => 'mod_booking.create_option',
                'input' => ['text' => 'Yoga im Park', 'weekdays' => 'MO,WE', 'maxanswers' => 20],
            ]]]],
        ];
    }

    /**
     * Run the runtime's bookkeeping of an open clarification and return the record it left.
     *
     * @param conversation_store $store
     * @param int $threadid
     * @param array $result
     * @return array
     */
    private function record_after(conversation_store $store, int $threadid, array $result): array {
        $registry = skill_registry::make_default();
        $runtime = new agent_runtime(
            $registry,
            new orchestrator($registry, new interpreter($registry), $store),
            $store,
            new authorization_service()
        );
        $method = (new \ReflectionClass($runtime))->getMethod('maintain_clarification_origin_task');
        $method->setAccessible(true);
        $method->invoke($runtime, $threadid, $result);
        $raw = (string)$store->get_thread_metadata_value($threadid, 'clarification_pending_action');
        return (array)json_decode($raw, true);
    }

    /**
     * A thread of the admin.
     *
     * @return array{0: conversation_store, 1: int}
     */
    private function thread(): array {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $store = new conversation_store();
        $threadid = (int)$store->create_fresh_thread((int)$USER->id, 1)->id;
        $store->add_message($threadid, 'user', 'Lege Yoga im Park an, montags und mittwochs um 18 Uhr, 20 Plätze');
        return [$store, $threadid];
    }

    /**
     * Without the flag the record is what it was: skill, codes and the question. Nothing else is stored.
     */
    public function test_without_the_flag_the_record_is_unchanged(): void {
        [$store, $threadid] = $this->thread();

        $record = $this->record_after($store, $threadid, $this->duplicate_question());

        $this->assertSame(['skill', 'issue_codes', 'question'], array_keys($record));
    }

    /**
     * With the flag the record also holds the choices and the parameters of the attempted command, both bounded.
     */
    public function test_with_the_flag_the_record_keeps_choices_and_attempt(): void {
        [$store, $threadid] = $this->thread();
        set_config(runtime_feature_flags::PENDING_CLARIFICATION_DETAILS, 1, 'bookingextension_agent');

        $record = $this->record_after($store, $threadid, $this->duplicate_question(20));

        $this->assertSame('mod_booking.create_option', $record['skill']);
        $this->assertSame('duplicate', $record['choices'][0]['field']);
        $this->assertCount(12, $record['choices'][0]['candidates'], 'at most twelve choices of a group are kept');
        $this->assertSame(
            ['id' => 'update', 'label' => 'Update the existing option "Yoga im Park" (id=2225)'],
            $record['choices'][0]['candidates'][0]
        );
        $this->assertSame(120, \core_text::strlen($record['choices'][0]['candidates'][5]['label']), 'a label is cut');
        $this->assertSame('MO,WE', $record['attempted_input']['weekdays']);
        $this->assertSame(20, $record['attempted_input']['maxanswers']);

        // The command of another skill is not the attempt, and a very long one is not kept.
        $other = $this->duplicate_question();
        $other['planner_result']['parameter_construction']['commands'][0]['skill'] = 'mod_booking.update_option';
        $this->assertArrayNotHasKey('attempted_input', $this->record_after($store, $threadid, $other));
        $long = $this->duplicate_question();
        $long['planner_result']['parameter_construction']['commands'][0]['input']['description'] = str_repeat('x', 2000);
        $this->assertArrayNotHasKey('attempted_input', $this->record_after($store, $threadid, $long));

        // The record goes with the clarification: a turn that resolves clears all of it.
        $this->record_after($store, $threadid, ['response_type' => 'confirmation_request', 'message' => 'Create it?']);
        $this->assertSame('', (string)$store->get_thread_metadata_value($threadid, 'clarification_pending_action'));
    }

    /**
     * The selector sees the choices as values; the constructor sees the choices and the attempted parameters; a
     * record without them leaves both prompts as they were.
     */
    public function test_the_prompts_carry_what_the_record_keeps(): void {
        $this->resetAfterTest();
        $registry = $this->createMock(skill_registry::class);
        $builder = new phase_prompt_bundle_builder($registry, new orchestrator_prompt_profile_service());
        $messages = [(object)['role' => 'user', 'content' => 'die vorhandene aktualisieren']];
        $basic = [
            'skill' => 'mod_booking.create_option',
            'issue_codes' => ['DUPLICATE_TITLE_CONFIRM_REQUIRED'],
            'question' => 'An option "Yoga im Park" exists already (id=2225). Update it or create a second one?',
        ];
        $details = $basic + [
            'choices' => [['field' => 'duplicate', 'candidates' => [
                ['id' => 'update', 'label' => 'Update the existing option "Yoga im Park" (id=2225)'],
                ['id' => 'create', 'label' => 'Create a second option'],
            ]]],
            'attempted_input' => ['text' => 'Yoga im Park', 'weekdays' => 'MO,WE'],
        ];
        $prompt = fn(string $phase, array $pending): string => $builder->build_prompt(
            'SYS',
            $messages,
            [],
            $phase,
            '',
            [],
            false,
            [],
            '',
            null,
            $pending
        );
        $selection = orchestrator_prompt_profile_service::PHASE_SELECTION;
        $construction = orchestrator_prompt_profile_service::PHASE_PARAMETER_CONSTRUCTION;

        $selector = $prompt($selection, $details);
        $this->assertStringContainsString('- choices offered for duplicate:', $selector);
        $this->assertStringContainsString("  - id=update label=\"Update the existing option 'Yoga im Park'", $selector);
        $this->assertStringNotContainsString('parameters of that command', $selector, 'the attempt is for the constructor');

        $constructor = $prompt($construction, $details);
        $this->assertStringContainsString('[PENDING CLARIFICATION CONTEXT]', $constructor);
        $attempt = '- parameters of that command: {"text":"Yoga im Park","weekdays":"MO,WE"}';
        $this->assertStringContainsString($attempt, $constructor);
        $this->assertStringContainsString('  - id=create label="Create a second option"', $constructor);

        // A record as it is without the flag: the selector's block has no choices, the constructor has no block.
        $this->assertStringNotContainsString('choices offered', $prompt($selection, $basic));
        $this->assertStringNotContainsString('[PENDING CLARIFICATION CONTEXT]', $prompt($construction, $basic));
    }

    /**
     * What goes into a prompt is masked: a person's name in a choice or in the attempted parameters becomes a token.
     */
    public function test_choices_and_attempt_are_masked(): void {
        [$store, $threadid] = $this->thread();
        $this->getDataGenerator()->create_user(['firstname' => 'Gerda', 'lastname' => 'Quellhuber']);
        set_config('aiprivacymode', 'strict', 'bookingextension_agent');
        \cache::make('bookingextension_agent', 'aiprivacynames')->purge();
        $service = (new \ReflectionClass(planner_phase_service::class))->newInstanceWithoutConstructor();
        $storeprop = new \ReflectionProperty(planner_phase_service::class, 'store');
        $storeprop->setAccessible(true);
        $storeprop->setValue($service, $store);
        $mask = new \ReflectionMethod(planner_phase_service::class, 'mask_pending_clarification_details');
        $mask->setAccessible(true);

        $masked = $mask->invoke($service, $threadid, [
            'skill' => 'mod_booking.create_option',
            'question' => 'Exists already.',
            'choices' => [['field' => 'optionid', 'candidates' => [
                ['id' => '2225', 'label' => 'Consultation with Gerda Quellhuber'],
            ]]],
            'attempted_input' => ['text' => 'Consultation', 'teacherquery' => 'Gerda Quellhuber'],
        ]);

        $flat = (string)json_encode($masked, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Quellhuber', $flat);
        $this->assertStringContainsString('Consultation with ANON_USER_', $flat);
        $this->assertSame('2225', $masked['choices'][0]['candidates'][0]['id'], 'an id stays an id');
        $this->assertSame('Consultation', $masked['attempted_input']['text']);
        $this->assertSame(1, preg_match('/^ANON_USER_\d+/', (string)$masked['attempted_input']['teacherquery']));
    }
}
