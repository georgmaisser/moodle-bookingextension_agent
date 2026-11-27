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
use bookingextension_agent\local\wizard\course\skills\scaffold_course_content_skill;
use bookingextension_agent\local\wizard\services\llm\llm_call_service;
use bookingextension_agent\local\wizard\services\questions\question_generation_service;
use context_course;

/**
 * A question the model wrote without braces around its answers is not lost without a second attempt.
 *
 * Wunderbyte-GmbH/Wunderbyte-GmbH#2893: quizzes came out with fewer questions than asked for. In one of ten replies
 * the content model wrote some questions with their answers on plain lines ("= Handel", "~ Bergbau") and no braces.
 * Only blocks with an answer block in braces are questions (#2493), so these were left out, and a reply with fewer
 * questions than requested passes (thread 587), so nobody asked the model again.
 *
 * Pinned here, by GIFT syntax only: a reply that is short and holds questions without an answer block gets one repair
 * round with that feedback; when the repair round brings no more well-formed questions the first reply stands, so the
 * result is never smaller than before. Unchanged: a reply with the requested number passes whatever else it holds,
 * and fewer well-formed questions with nothing lost pass at once and are reported with their real count.
 *
 * The rules of the prompt stay as they were, and that is pinned too. Rules that showed the braces for every question
 * type were measured on the content model (27.11.2026): they ended the replies without braces (0 of 90 against 15 of
 * 90), but with the bare topic "Graz" as the source the reply held a single question of ten in 7 of 24 first attempts
 * against 2 of 38. The repair round brings the lost questions back without that side effect.
 *
 * @package    bookingextension_agent
 * @category   test
 * @covers     \bookingextension_agent\local\wizard\services\questions\question_generation_service
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class question_generation_answer_block_test extends advanced_testcase {
    /**
     * Reset the scripted responder after every test.
     */
    protected function tearDown(): void {
        llm_call_service::set_test_responder(null);
        parent::tearDown();
    }

    /**
     * The reply shape of the ticket (stored answer 1743, five asked): two questions in braces, three with their
     * answers on plain lines.
     *
     * @return string
     */
    private function reply_of_the_ticket(): string {
        return implode("\n", [
            '::Wikinger Gesellschaft::',
            'Welcher Bereich gehörte NICHT zu den zentralen Aspekten des Lebens der Wikinger?',
            '~ Gesellschaft',
            '~ Alltag',
            '= Industrie',
            '~ Handel',
            '',
            '::Wikinger Handel::',
            'Welche Tätigkeit war ein wichtiger Teil des Wikingerlebens?',
            '= Handel',
            '~ Landwirtschaft',
            '~ Bergbau',
            '~ Textilproduktion',
            '',
            '::Wikinger Seefahrt::',
            'Waren die Wikinger für ihre Seefahrt bekannt? {TRUE}',
            '',
            '::Wikinger Religion::',
            'Nenne einen zentralen Bereich der Wikingerkultur.',
            '= Religion',
            '= Mythen',
            '',
            '::Wikinger kulturelles Erbe::',
            'Gehörte das kulturelle Erbe zu den Themen, die das Leben der Wikinger prägten? {TRUE}',
        ]);
    }

    /**
     * A reply with a number of importable questions and a number of questions that lack the braces.
     *
     * @param int $wellformed
     * @param int $lost
     * @param string $prefix makes the names of the questions of two replies differ
     * @return string
     */
    private function reply(int $wellformed, int $lost, string $prefix = 'A'): string {
        $lines = [];
        for ($i = 1; $i <= $wellformed; $i++) {
            $lines[] = '::' . $prefix . ' whole ' . $i . ':: Which answer is right for item ' . $i . '? {';
            $lines[] = '=Right ' . $i;
            $lines[] = '~Wrong ' . $i;
            $lines[] = '~Also wrong ' . $i;
            $lines[] = '}';
            $lines[] = '';
        }
        for ($i = 1; $i <= $lost; $i++) {
            $lines[] = '::' . $prefix . ' open ' . $i . '::';
            $lines[] = 'Which answer is right for open item ' . $i . '?';
            $lines[] = '= Right ' . $i;
            $lines[] = '~ Wrong ' . $i;
            $lines[] = '';
        }
        return implode("\n", $lines);
    }

    /**
     * Script the model: the replies are handed out in order, the last one repeats; every prompt is kept.
     *
     * @param array $replies strings, or arrays in the form of a provider result
     * @param array $prompts filled with the prompts of the calls
     */
    private function script(array $replies, array &$prompts): void {
        $prompts = [];
        llm_call_service::set_test_responder(
            static function (string $actionclass, string $prompt) use ($replies, &$prompts) {
                $prompts[] = $prompt;
                return $replies[min(count($prompts), count($replies)) - 1];
            }
        );
    }

    /**
     * A service and the arguments of a call outside a thread.
     *
     * @return array{0: question_generation_service, 1: int, 2: int}
     */
    private function service(): array {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        return [
            new question_generation_service(new conversation_store()),
            (int)context_course::instance($course->id)->id,
            (int)$USER->id,
        ];
    }

    /**
     * Questions without an answer block are found by their ::name:: and the missing braces; reasoning is not one.
     */
    public function test_questions_without_an_answer_block_are_found(): void {
        $reply = $this->reply_of_the_ticket();
        $this->assertCount(2, question_generation_service::question_blocks($reply));
        $this->assertCount(3, question_generation_service::unanswered_blocks($reply));

        // The other stored shape (answer 1777 of thread 12426): the answer block is opened and never closed.
        $unclosed = "::Erbe Roms::Rom gilt als Grundstein welcher Institution? {\n=Europäische Union ~NATO\n";
        $this->assertCount(0, question_generation_service::question_blocks($unclosed));
        $this->assertCount(1, question_generation_service::unanswered_blocks($unclosed));

        $reasoning = "The user wants five questions.\n\n1. multichoice: a draft\n::Name:: Is this one whole? {TRUE}\n";
        $this->assertCount(1, question_generation_service::question_blocks($reasoning));
        $this->assertCount(0, question_generation_service::unanswered_blocks($reasoning));
    }

    /**
     * The rule lines of the prompt for the question types are the measured ones (see the class comment): a change to
     * them needs a measurement on documents and on bare topics before it is kept.
     */
    public function test_the_rules_of_the_prompt_for_the_question_types_stay(): void {
        $prompt = question_generation_service::build_prompt('X', ['count' => 5]);
        $rules = array_values(array_filter(
            explode("\n", $prompt),
            static fn(string $line): bool => (bool)preg_match('/^- (multichoice|truefalse|shortanswer):/', $line)
        ));
        $this->assertSame([
            '- multichoice: exactly one correct answer with "=", the others as distractors with "~".',
            '- truefalse: end with {TRUE} or {FALSE}.',
            '- shortanswer: one or more accepted answers, each prefixed with "=".',
        ], $rules);
        $this->assertStringNotContainsString('pair of braces', $prompt);
    }

    /**
     * A short reply that holds questions without braces fails the attempt once, and the feedback names the braces;
     * the next reply with all questions is taken.
     */
    public function test_a_short_reply_with_lost_questions_gets_one_repair_round(): void {
        [$service, $contextid, $userid] = $this->service();
        $prompts = [];
        $this->script([$this->reply_of_the_ticket(), $this->reply(5, 0)], $prompts);

        $first = $service->generate_gift(0, $contextid, $userid, 'Die Wikinger.', ['count' => 5]);
        $this->assertFalse((bool)$first['success'], 'three of five questions are lost: the attempt fails');
        $this->assertStringContainsString('3', (string)$first['error']);
        $this->assertStringContainsString('{', (string)$first['error']);
        $this->assertStringContainsString('}', (string)$first['error']);

        $second = $service->generate_gift(0, $contextid, $userid, 'Die Wikinger.', ['count' => 5], (string)$first['error']);
        $this->assertTrue((bool)$second['success'], (string)$second['error']);
        $this->assertCount(5, question_generation_service::question_blocks((string)$second['gift']));
        $this->assertCount(2, $prompts);
        $this->assertStringContainsString((string)$first['error'], $prompts[1], 'the feedback reaches the model');
    }

    /**
     * When the repair round brings no more well-formed questions the first reply stands: never fewer than before.
     *
     * @dataProvider repair_rounds_that_bring_no_more
     * @param mixed $secondreply
     */
    public function test_a_repair_round_that_brings_no_more_keeps_the_first_reply($secondreply): void {
        [$service, $contextid, $userid] = $this->service();
        $prompts = [];
        $this->script([$this->reply(4, 1, 'First'), $secondreply], $prompts);

        $first = $service->generate_gift(0, $contextid, $userid, 'Source.', ['count' => 5]);
        $this->assertFalse((bool)$first['success']);

        $second = $service->generate_gift(0, $contextid, $userid, 'Source.', ['count' => 5], (string)$first['error']);
        $this->assertTrue((bool)$second['success'], (string)$second['error']);
        $blocks = question_generation_service::question_blocks((string)$second['gift']);
        $this->assertCount(4, $blocks, 'the four well-formed questions of the first reply');
        $this->assertStringContainsString('First whole 1', $blocks[0]);
    }

    /**
     * Second replies that are no gain over a first reply with four well-formed questions.
     *
     * @return array
     */
    public static function repair_rounds_that_bring_no_more(): array {
        $two = "::Second 1:: One? {TRUE}\n\n::Second 2:: Two? {FALSE}\n\n::Second 3::\nThree?\n= yes\n";
        $seven = '';
        for ($i = 1; $i <= 7; $i++) {
            $seven .= '::Second ' . $i . ':: Statement ' . $i . '. {TRUE}' . "\n\n";
        }
        return [
            'fewer well-formed questions' => [$two],
            'the provider fails' => [['content' => '', 'success' => false, 'errormessage' => 'gateway timeout']],
            'more questions than requested' => [$seven],
            'no GIFT at all' => ['I am sorry, I cannot do that.'],
        ];
    }

    /**
     * Only one repair round: a second short reply with lost questions is taken with what it holds.
     */
    public function test_there_is_one_repair_round_only(): void {
        [$service, $contextid, $userid] = $this->service();
        $prompts = [];
        $this->script([$this->reply(2, 3, 'First'), $this->reply(4, 1, 'Second')], $prompts);

        $first = $service->generate_gift(0, $contextid, $userid, 'Source.', ['count' => 5]);
        $this->assertFalse((bool)$first['success']);
        $second = $service->generate_gift(0, $contextid, $userid, 'Source.', ['count' => 5], (string)$first['error']);
        $this->assertTrue((bool)$second['success'], (string)$second['error']);
        $blocks = question_generation_service::question_blocks((string)$second['gift']);
        $this->assertCount(4, $blocks, 'the better reply stands');
        $this->assertStringContainsString('Second whole 1', $blocks[0]);
    }

    /**
     * Unchanged: a reply with the requested number of questions passes at once, whatever else it holds (a draft
     * with a ::name:: and no braces is the reasoning shape of #2493, not a lost question).
     */
    public function test_a_reply_with_the_requested_number_passes_at_once(): void {
        [$service, $contextid, $userid] = $this->service();
        $prompts = [];
        $this->script(["::Draft::\nA first idea, not final.\n\n" . $this->reply(5, 0)], $prompts);

        $result = $service->generate_gift(0, $contextid, $userid, 'Source.', ['count' => 5]);
        $this->assertTrue((bool)$result['success'], (string)$result['error']);
        $this->assertCount(5, question_generation_service::question_blocks((string)$result['gift']));
        $this->assertCount(1, $prompts);
    }

    /**
     * Unchanged (thread 587): fewer well-formed questions with nothing lost pass at once, the model is not pushed
     * to pad the set.
     */
    public function test_fewer_well_formed_questions_pass_without_a_repair_round(): void {
        [$service, $contextid, $userid] = $this->service();
        $prompts = [];
        $this->script([$this->reply(3, 0)], $prompts);

        $result = $service->generate_gift(0, $contextid, $userid, 'Source.', ['count' => 5]);
        $this->assertTrue((bool)$result['success'], (string)$result['error']);
        $this->assertCount(3, question_generation_service::question_blocks((string)$result['gift']));
        $this->assertCount(1, $prompts);
    }

    /**
     * Through a skill: the final quiz of a course asks for eight questions, the first reply loses three of them,
     * the repair round brings all eight. The quiz holds eight questions and the result reports eight.
     */
    public function test_the_quiz_of_a_course_gets_the_requested_number_after_the_repair_round(): void {
        [$slots, $reported, $giftcalls] = $this->scaffold_with_replies([$this->reply(5, 3, 'First'), $this->reply(8, 0, 'Second')]);
        $this->assertSame(8, $slots, 'the quiz holds the eight questions of the repair round');
        $this->assertSame(8, $reported);
        $this->assertSame(2, $giftcalls);
    }

    /**
     * Through a skill: both replies are short. The quiz is created with the better of the two and the real number
     * is reported (thread 587), no failure.
     */
    public function test_the_quiz_of_a_course_keeps_the_better_reply_when_both_are_short(): void {
        [$slots, $reported, $giftcalls] = $this->scaffold_with_replies([$this->reply(5, 3, 'First'), $this->reply(4, 4, 'Second')]);
        $this->assertSame(5, $slots, 'the five well-formed questions of the first reply');
        $this->assertSame(5, $reported);
        $this->assertSame(2, $giftcalls);
    }

    /**
     * Create a course with a final quiz of eight questions through the scaffold skill, with scripted GIFT replies.
     *
     * @param string[] $giftreplies
     * @return int[] questions in the quiz, questions reported by the result, calls for questions
     */
    private function scaffold_with_replies(array $giftreplies): array {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $contextid = (int)context_course::instance($course->id)->id;

        $giftcalls = 0;
        llm_call_service::set_test_responder(
            static function (string $actionclass, string $prompt) use ($giftreplies, &$giftcalls): string {
                if (str_contains($prompt, 'GIFT format')) {
                    $giftcalls++;
                    return $giftreplies[min($giftcalls, count($giftreplies)) - 1];
                }
                if (str_contains($prompt, 'drafting the structure')) {
                    return json_encode([
                        'welcometitle' => 'Willkommen',
                        'welcomehtml' => '<p>Willkommen!</p>',
                        'overviewhtml' => '<h3>Ziele</h3><p>Überblick.</p>',
                        'chapters' => [['title' => 'Alltag und Gesellschaft'], ['title' => 'Seefahrt und Schiffe']],
                        'summarytitle' => 'Zusammenfassung',
                        'summaryhtml' => '<p>Recap.</p>',
                    ]);
                }
                return '<h3>Abschnitt</h3><p>' . str_repeat('Inhalt. ', 50) . '</p>';
            }
        );

        $skill = new scaffold_course_content_skill();
        $dto = $skill->preflight(
            ['topic' => 'Das Leben der Wikinger', 'chapters' => 2, 'finalquiz' => true, 'quizquestions' => 8],
            $contextid,
            (int)$USER->id
        );
        $this->assertSame('pass', $dto->to_array()['status'], json_encode($dto->issues));
        $result = $skill->execute($dto->preparedinput, $contextid, (int)$USER->id);
        $this->assertSame('executed', $result['status'], (string)($result['detail'] ?? ''));

        $quizzes = array_values(array_filter(
            get_fast_modinfo(get_course($course->id), (int)$USER->id)->get_cms(),
            static fn($cm): bool => $cm->modname === 'quiz'
        ));
        $this->assertCount(1, $quizzes);
        return [
            (int)$DB->count_records('quiz_slots', ['quizid' => (int)$quizzes[0]->instance]),
            (int)(((array)($result['produced_outputs'] ?? []))['questions'] ?? -1),
            $giftcalls,
        ];
    }
}
