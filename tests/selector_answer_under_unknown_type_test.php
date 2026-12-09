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
 * A selector answer that says something without a command, under a type the contract does not name.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use bookingextension_agent\local\wizard\interpreter;
use bookingextension_agent\local\wizard\skill_registry_factory;

/**
 * The selection prompt heads its second decision rule "ALREADY DONE" and tells the model to answer it with
 * response_type=sufficient. The model sometimes writes the heading as the type: "already_done" 37 times,
 * "ALREADY_DONE" once and "decision_order_2" twice in the 14,483 stored selector answers from 25.11. to
 * 09.12.2026. The interpreter then looked for a command, found none, the retry brought the same answer and the
 * user read "Es ist ein Fehler aufgetreten" (Praxissuite P1-5, 4 of the last 9 conversations; run t65, thread
 * 17566, selector calls 158328 and 158329). Such an answer is the selector saying that nothing is left to do.
 *
 * @covers \bookingextension_agent\local\wizard\interpreter
 */
final class selector_answer_under_unknown_type_test extends \advanced_testcase {
    /**
     * Set up the engine aliases.
     */
    protected function setUp(): void {
        \bookingextension_agent\local\wizard\testing\mod_booking_dependency::require_installed();
        \mod_booking\local\wizard\engine_component::ensure_engine_aliases();
        parent::setUp();
    }

    /**
     * Interprets a selector answer.
     *
     * @param array $answer
     * @return array
     */
    private function select(array $answer): array {
        $interpreter = new interpreter(skill_registry_factory::get_default());
        return $interpreter->interpret_phase_output(
            json_encode($answer),
            'selection',
            ['contextid' => 12, 'userid' => 34, 'lastusermessage' => 'Morgen habe ich eine Veranstaltung.']
        );
    }

    /**
     * The types the model wrote, as stored.
     *
     * @return array[]
     */
    public static function heading_as_type_provider(): array {
        return [
            'already_done (37 stored answers)' => ['already_done'],
            'ALREADY_DONE (1)' => ['ALREADY_DONE'],
            'decision_order_2 (2)' => ['decision_order_2'],
        ];
    }

    /**
     * No command, a message: the answer is read as sufficient with that message, not as a broken selection.
     *
     * @dataProvider heading_as_type_provider
     * @param string $type
     */
    public function test_a_message_without_a_command_is_read_as_sufficient(string $type): void {
        $message = 'Die Buchungsoption "Präsentation Agent" existiert bereits.';
        $result = $this->select([
            'response_type' => $type,
            'commands' => [],
            'planned_steps' => [],
            'next_step_intent' => '',
            'message' => $message,
            'lang' => 'de',
            'user_lang' => 'de',
        ]);

        $this->assertSame('sufficient', $result['response_type'], json_encode($result));
        $this->assertSame($message, $result['message']);
        $this->assertSame([], (array)($result['commands'] ?? []));
        $this->assertSame([], (array)($result['errors'] ?? []));
        $this->assertNotContains('CONTRACT_SELECTION_SINGLE_COMMAND_REQUIRED', (array)($result['issue_codes'] ?? []));
    }

    /**
     * Nothing said and nothing selected stays the contract error it was (stored selector call 158359).
     */
    public function test_an_unknown_type_without_message_and_command_stays_an_error(): void {
        $result = $this->select(['response_type' => 'decision_order_2', 'commands' => [], 'message' => '']);

        $this->assertSame('error', $result['response_type']);
        $this->assertContains('CONTRACT_SELECTION_SINGLE_COMMAND_REQUIRED', (array)($result['issue_codes'] ?? []));
    }

    /**
     * An unknown type beside a command is a selection, as before: the command decides.
     */
    public function test_an_unknown_type_with_a_command_is_still_that_selection(): void {
        $result = $this->select([
            'response_type' => 'already_done',
            'commands' => [['skill' => 'mod_booking.create_option', 'input' => []]],
            'message' => 'Die Buchungsoption existiert bereits.',
        ]);

        $this->assertSame('mod_booking.create_option', (string)($result['selected_skill'] ?? ''), json_encode($result));
        $this->assertNotSame('sufficient', $result['response_type']);
    }

    /**
     * The four types of the contract are read as before.
     */
    public function test_the_types_of_the_contract_are_untouched(): void {
        $call = $this->select([
            'response_type' => 'skill_call',
            'commands' => [['skill' => 'mod_booking.create_option', 'input' => []]],
        ]);
        $this->assertSame('skill_call', $call['response_type'], json_encode($call));
        $this->assertSame('mod_booking.create_option', (string)($call['selected_skill'] ?? ''));

        $sufficient = $this->select(['response_type' => 'sufficient', 'commands' => []]);
        $this->assertSame('sufficient', $sufficient['response_type']);

        $question = $this->select(['response_type' => 'clarification', 'commands' => [], 'message' => 'Welche Option?']);
        $this->assertSame('clarification', $question['response_type']);
        $this->assertSame('Welche Option?', $question['message']);
    }
}
