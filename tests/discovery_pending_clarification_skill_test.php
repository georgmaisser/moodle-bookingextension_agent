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

namespace bookingextension_agent;

use advanced_testcase;
use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\skill_registry_factory;
use bookingextension_agent\local\wizard\services\assistant_state_guidance_service;
use bookingextension_agent\local\wizard\services\completed_command_history_service;
use bookingextension_agent\local\wizard\services\discovery_phase_service;
use bookingextension_agent\local\wizard\services\orchestrator_prompt_profile_service;
use bookingextension_agent\local\wizard\services\orchestrator_routing_service;
use bookingextension_agent\local\wizard\services\phase_prompt_bundle_builder;
use bookingextension_agent\local\wizard\services\planner_catalog_service;
use bookingextension_agent\local\wizard\services\runtime_context_block_builder;
use bookingextension_agent\local\wizard\services\turn_skill_exclusions;

/**
 * The skill whose question is open is among the cards of the next selection.
 *
 * After a skill's question the selector prompt names that skill and asks to select it again when the reply answers
 * the question. The cards of a turn are found by the words of the reply, and a reply need not resemble the skill:
 * after "for the 5 options of this conversation or for all 194?" the reply "die fünf neuen" brought 13 cards without
 * the skill that had asked, and the selector took a neighbour (Praxissuite run t81 of 14.12.2026, threads 18435 and
 * 18438). The engine knows the skill from its own record of the question, so it keeps that card on the table.
 *
 * @package    bookingextension_agent
 * @category   test
 * @covers     \bookingextension_agent\local\wizard\services\discovery_phase_service
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class discovery_pending_clarification_skill_test extends advanced_testcase {
    /** @var string The skill that asked. */
    private const ASKED = 'mod_booking.bulk_update_options';

    /**
     * Skip when mod_booking is not installed (generated local_wizard plugin).
     */
    protected function setUp(): void {
        \bookingextension_agent\local\wizard\testing\mod_booking_dependency::require_installed();
        parent::setUp();
    }

    /**
     * Build the service over the given store.
     *
     * @param conversation_store $store
     * @return discovery_phase_service
     */
    private function service(conversation_store $store): discovery_phase_service {
        $registry = skill_registry_factory::get_default();
        $catalogsvc = new planner_catalog_service(new assistant_state_guidance_service());
        return new discovery_phase_service(
            $store,
            $registry,
            new orchestrator_routing_service('planner'),
            new orchestrator_prompt_profile_service(),
            $catalogsvc,
            new runtime_context_block_builder($store, new completed_command_history_service($store), $catalogsvc),
            new phase_prompt_bundle_builder($registry, new orchestrator_prompt_profile_service())
        );
    }

    /**
     * The names of the skills the catalog holds after the step under test.
     *
     * @param conversation_store $store
     * @param array $catalog
     * @param array $contracts
     * @param int $threadid
     * @return string[]
     */
    private function names_after(conversation_store $store, array $catalog, array $contracts, int $threadid): array {
        $svc = $this->service($store);
        $m = new \ReflectionMethod($svc, 'ensure_pending_clarification_skill');
        $m->setAccessible(true);
        $out = (array)$m->invoke($svc, $catalog, $contracts, $threadid);
        return array_map(static fn(array $entry): string => (string)($entry['skill'] ?? ''), $out);
    }

    /**
     * A conversation in which the given skill asked and the person answered in their own words.
     *
     * @param conversation_store $store
     * @param string $record The stored record of the open question; '' for none.
     * @return int thread id
     */
    private function thread_after_a_question(conversation_store $store, string $record): int {
        global $USER;
        $thread = $store->create_fresh_thread((int)$USER->id, 1);
        $threadid = (int)$thread->id;
        $store->add_message($threadid, 'user', 'und die trainerin? bei allen');
        $store->add_message($threadid, 'user', 'die fünf neuen');
        if ($record !== '') {
            $store->set_thread_metadata_value($threadid, 'clarification_pending_action', $record);
        }
        return $threadid;
    }

    /**
     * The record the engine writes for a skill's question.
     *
     * @param string $skill
     * @return string
     */
    private static function record(string $skill): string {
        return (string)json_encode([
            'skill' => $skill,
            'issue_codes' => ['BULK_SCOPE_CHOICE_REQUIRED', 'PREFLIGHT_CHOICES_OFFERED'],
            'question' => 'Soll die Änderung für die 5 Buchungsoptionen gelten, die in diesem Gespräch angelegt wurden?',
        ]);
    }

    /**
     * The cards the reply found, and the skills the person may use.
     *
     * @return array[] [cards, contracts]
     */
    private static function cards_and_contracts(): array {
        $cards = [['skill' => 'mod_booking.update_option_trainer'], ['skill' => 'course.update_quiz']];
        $contracts = [
            ['skill' => 'mod_booking.update_option_trainer', 'description' => 'Set the trainer of one option.'],
            ['skill' => 'course.update_quiz', 'description' => 'Change a quiz.'],
            ['skill' => self::ASKED, 'description' => 'Change fields on many booking options at once.'],
        ];
        return [$cards, $contracts];
    }

    /**
     * The card of the skill that asked is added when the reply did not find it.
     */
    public function test_the_skill_of_the_open_question_is_added(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $store = new conversation_store();
        $threadid = $this->thread_after_a_question($store, self::record(self::ASKED));
        [$cards, $contracts] = self::cards_and_contracts();

        $names = $this->names_after($store, $cards, $contracts, $threadid);

        $this->assertSame(['mod_booking.update_option_trainer', 'course.update_quiz', self::ASKED], $names);
    }

    /**
     * A card the reply found already is not added a second time.
     */
    public function test_a_card_that_is_there_is_not_added_twice(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $store = new conversation_store();
        $threadid = $this->thread_after_a_question($store, self::record('mod_booking.update_option_trainer'));
        [$cards, $contracts] = self::cards_and_contracts();

        $names = $this->names_after($store, $cards, $contracts, $threadid);

        $this->assertSame(['mod_booking.update_option_trainer', 'course.update_quiz'], $names);
    }

    /**
     * Without an open question the cards stay as the reply found them.
     */
    public function test_without_an_open_question_nothing_is_added(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $store = new conversation_store();
        $threadid = $this->thread_after_a_question($store, '');
        [$cards, $contracts] = self::cards_and_contracts();

        $names = $this->names_after($store, $cards, $contracts, $threadid);

        $this->assertSame(['mod_booking.update_option_trainer', 'course.update_quiz'], $names);
    }

    /**
     * A skill the construction rejected in this turn stays out, also when its question is the open one.
     */
    public function test_a_skill_excluded_for_the_turn_stays_out(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $store = new conversation_store();
        $threadid = $this->thread_after_a_question($store, self::record(self::ASKED));
        turn_skill_exclusions::exclude($store, $threadid, self::ASKED, 'The request names one option only.');
        [$cards, $contracts] = self::cards_and_contracts();

        $names = $this->names_after($store, $cards, $contracts, $threadid);

        $this->assertNotContains(self::ASKED, $names);
        $this->assertCount(2, $names);
    }

    /**
     * A skill the person may not use has no contract in the list and is not added.
     */
    public function test_a_skill_the_person_may_not_use_is_not_added(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $store = new conversation_store();
        $threadid = $this->thread_after_a_question($store, self::record(self::ASKED));
        [$cards, $contracts] = self::cards_and_contracts();
        $contracts = array_values(array_filter($contracts, static fn(array $c): bool => $c['skill'] !== self::ASKED));

        $names = $this->names_after($store, $cards, $contracts, $threadid);

        $this->assertSame(['mod_booking.update_option_trainer', 'course.update_quiz'], $names);
    }

    /**
     * A record that cannot be read, or one without a skill, changes nothing.
     */
    public function test_an_unreadable_record_changes_nothing(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$cards, $contracts] = self::cards_and_contracts();
        $records = [
            'no json at all',
            (string)json_encode(['question' => 'Which one?']),
            (string)json_encode(['skill' => '  ']),
        ];
        foreach ($records as $record) {
            $store = new conversation_store();
            $threadid = $this->thread_after_a_question($store, $record);

            $names = $this->names_after($store, $cards, $contracts, $threadid);

            $this->assertSame(['mod_booking.update_option_trainer', 'course.update_quiz'], $names, $record);
        }
    }
}
