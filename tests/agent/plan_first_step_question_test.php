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

use basic_testcase;
use bookingextension_agent\local\wizard\services\plan_first_step_question;

/**
 * The question for the first step of a plan: its prompt, the reading of its answer, the step it names.
 *
 * @package    bookingextension_agent
 * @category   test
 * @covers     \bookingextension_agent\local\wizard\services\plan_first_step_question
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class plan_first_step_question_test extends basic_testcase {
    /**
     * The question is the text that was measured on the stored prompts (15.12.2026, 35 of 35). A changed word
     * changes this checksum: measure again before you update it.
     */
    public function test_the_question_is_the_measured_text(): void {
        $this->assertSame('3f17c0fc07c8246a6832a1121c4fac526846a0c5', sha1(plan_first_step_question::QUESTION));
        $this->assertStringStartsWith("[ENGINE QUESTION]\n", plan_first_step_question::QUESTION);
        $this->assertStringEndsWith('{"current_step_intent": "<the phrase>"}', plan_first_step_question::QUESTION);
    }

    /**
     * The prompt starts with the selection call as it was sent, so a prompt cache can reuse that prefix; then the
     * answer, the question and the turn marker.
     */
    public function test_the_prompt_keeps_the_selection_call_as_its_prefix(): void {
        $selector = "You are the SELECTOR.\n...\n[OUTPUT_REMINDER]\nRespond now.\n\n[ASSISTANT]\n";
        $answer = "  {\"response_type\": \"skill_call\", \"planned_steps\": [{\"intent\": \"b\"}]}\n";

        $prompt = plan_first_step_question::prompt($selector, $answer);

        $this->assertStringStartsWith(rtrim($selector) . "\n" . trim($answer) . "\n\n[ENGINE QUESTION]\n", $prompt);
        $this->assertStringEndsWith("\n\n[ASSISTANT]\n", $prompt);
        $this->assertSame(1, substr_count($prompt, plan_first_step_question::QUESTION));
    }

    /**
     * The call is told from the selection by the step of its debug source; the rest of the source stays.
     */
    public function test_the_source_names_the_question(): void {
        $this->assertSame(
            'orc|p=sel|st=first|ac=wpl|rt=wb|fb=0',
            plan_first_step_question::source('orc|p=sel|st=sr|ac=wpl|rt=wb|fb=0')
        );
        $this->assertSame('other|st=first|', plan_first_step_question::source('other'));
    }

    /**
     * The phrase is read from the object, also with words around it or a brace missing, and kept as one line.
     */
    public function test_the_phrase_is_read_from_the_answer(): void {
        $read = static fn(string $raw): string => plan_first_step_question::phrase($raw);

        $this->assertSame('set trainer for KI in Moodle 1', $read('{"current_step_intent": "set trainer for KI in Moodle 1"}'));
        $this->assertSame('book Führung 2', $read("Here it is:\n{\"current_step_intent\": \"book Führung 2\"}\nDone."));
        $this->assertSame('create "Yoga" option', $read('{"current_step_intent": "create \"Yoga\" option"'));
        $this->assertSame('one line only', $read("{\"current_step_intent\": \" one\\nline \\t only \"}"));
        $this->assertSame(200, \core_text::strlen($read(json_encode(['current_step_intent' => str_repeat('ä', 300)]))));
    }

    /**
     * No phrase: an empty one, the placeholder of the question itself, another type, another key, no JSON.
     */
    public function test_an_answer_without_a_phrase_names_nothing(): void {
        $answers = [
            '',
            '{"current_step_intent": ""}',
            '{"current_step_intent": "   "}',
            '{"current_step_intent": "<the phrase>"}',
            '{"current_step_intent": ["a", "b"]}',
            '{"next_step_intent": "create the option"}',
            'create the option',
        ];
        foreach ($answers as $raw) {
            $this->assertSame('', plan_first_step_question::phrase($raw), $raw);
        }
    }

    /**
     * A planned step with the same words as the phrase is the step built now and is not owed again; case and blanks
     * make no difference.
     */
    public function test_the_named_step_is_taken_from_the_planned_steps(): void {
        $planned = [['intent' => 'set trainer for KI 1'], ['intent' => 'set trainer for KI 2'], ['intent' => 'for KI 3']];

        $rest = plan_first_step_question::without_named_step($planned, '  Set  Trainer for ki 1 ');

        $this->assertSame([['intent' => 'set trainer for KI 2'], ['intent' => 'for KI 3']], $rest);
    }

    /**
     * Only the same words count, only the first such step goes, and an empty phrase takes nothing.
     */
    public function test_nothing_is_guessed_about_the_planned_steps(): void {
        $planned = [['intent' => 'add a quiz'], ['intent' => 'add a quiz'], ['intent' => 'set the trainer']];

        $this->assertSame($planned, plan_first_step_question::without_named_step($planned, 'add one quiz'));
        $this->assertSame(
            [['intent' => 'add a quiz'], ['intent' => 'set the trainer']],
            plan_first_step_question::without_named_step($planned, 'Add a quiz')
        );
        $this->assertSame($planned, plan_first_step_question::without_named_step($planned, '  '));
        $this->assertSame(['b'], plan_first_step_question::without_named_step(['a', 'b'], 'A'));
    }
}
