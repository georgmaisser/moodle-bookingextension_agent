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
 * A turn in which the selector says "already done" under a type of its own ends with a reply, not with an error.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use bookingextension_agent\external\ai_send_message;
use context_module;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/abstract_agent_testcase.php');
require_once(__DIR__ . '/scripted_llm_trait.php');

/**
 * Praxissuite P1-5 (run t65, thread 17566): the user repeats a request that is done, the selector answers
 * {"response_type": "already_done", "commands": [], "message": "... existiert bereits ..."}, twice, and the turn
 * ended as LOOP_RETRY_EXHAUSTED with "Es ist ein Fehler aufgetreten". The whole turn through the chat entry.
 *
 * @group bookingextension_agent
 * @group bookingextension_agent_agent
 * @covers \bookingextension_agent\local\wizard\interpreter
 * @covers \bookingextension_agent\local\wizard\agent_runtime
 */
final class selector_answer_under_unknown_type_turn_test extends abstract_agent_testcase {
    use scripted_llm_trait;

    /** What the selector said. */
    private const SAID = 'Die Buchungsoption "Präsentation Agent" existiert bereits.';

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

    protected function tearDown(): void {
        $this->clear_scripted_planner();
        parent::tearDown();
    }

    /**
     * The turn ends without an error and without a second selector round; the reply is written from what the
     * selector said.
     */
    public function test_the_turn_ends_with_a_reply(): void {
        $this->setUser($this->teacher);
        $_POST['sesskey'] = sesskey();
        [, , $threadid] = $this->build_runtime();
        $contextid = (int)context_module::instance((int)$this->booking->cmid)->id;
        $answer = json_encode([
            'response_type' => 'already_done',
            'commands' => [],
            'planned_steps' => [],
            'next_step_intent' => '',
            'message' => self::SAID,
            'lang' => 'de',
            'user_lang' => 'de',
        ], JSON_UNESCAPED_UNICODE);
        // The retry of the old behaviour would take the second entry.
        $this->install_scripted_planner([$answer, $answer], self::SAID);

        $turn = ai_send_message::execute(
            $contextid,
            'Morgen habe ich eine Veranstaltung, "Präsentation Agent", um 15:30h bis 16:30h. Ich bin trainer.',
            (int)$threadid
        );

        $this->assertNotSame('error', (string)($turn['response_type'] ?? ''), json_encode($turn));
        $codes = json_encode($turn);
        $this->assertStringNotContainsString('CONTRACT_SELECTION_SINGLE_COMMAND_REQUIRED', $codes);
        $this->assertStringNotContainsString('LOOP_RETRY_EXHAUSTED', $codes);
        $this->assertStringContainsString('existiert bereits', (string)($turn['message'] ?? ''), $codes);
        $this->assertCount(1, $this->scriptedplannerprompts, 'one selector call, no retry round');
    }
}
