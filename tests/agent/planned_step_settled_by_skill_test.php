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
 * A planned step a skill already did is skipped, not realized again (night run m9 of 01.12.2026: a second quiz).
 *
 * @package   bookingextension_agent
 * @category  test
 * @copyright 2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use bookingextension_agent\local\wizard\course\skills\scaffold_course_content_skill;
use bookingextension_agent\local\wizard\queue\queue_manager;
use bookingextension_agent\local\wizard\services\queue_status_policy;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/abstract_agent_testcase.php');

/**
 * Pins the skip of planned placeholders a skill's run settled.
 *
 * @group bookingextension_agent
 * @group bookingextension_agent_agent
 * @covers \bookingextension_agent\local\wizard\queue\queue_manager
 * @covers \bookingextension_agent\local\wizard\course\skills\scaffold_course_content_skill
 */
final class planned_step_settled_by_skill_test extends abstract_agent_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->enforcegeneratetextassertion = false;
    }

    /**
     * Only the planned quiz placeholders are skipped; other steps and other states stay as they were.
     */
    public function test_only_matching_planned_placeholders_are_skipped(): void {
        $this->setUser($this->teacher);
        [$store, , $threadid] = $this->build_runtime();
        $threadid = (int)$threadid;
        $queuesvc = new queue_manager($store);

        $quiz = $queuesvc->enqueue_placeholder($threadid, 0, 0, 'add_quiz');
        $quizwords = $queuesvc->enqueue_placeholder($threadid, 0, 0, 'add a quiz with five questions');
        $update = $queuesvc->enqueue_placeholder($threadid, 0, 0, 'update_quiz');
        $option = $queuesvc->enqueue_placeholder($threadid, 0, 0, 'Buchungsoption anlegen');
        $real = $queuesvc->enqueue_command($threadid, 0, 0, [
            'skill' => 'course.add_quiz',
            'input' => ['name' => 'Quiz'],
        ], 'mutating', 'queued');

        $skipped = $queuesvc->skip_planned_placeholders_matching(
            $threadid,
            [scaffold_course_content_skill::PLANNED_QUIZ_STEP],
            'course.scaffold_course_content'
        );

        $this->assertSame([(string)$quiz['queue_item_id'], (string)$quizwords['queue_item_id']], $skipped);
        $item = $queuesvc->get_queue_item($threadid, (string)$quiz['queue_item_id']);
        $this->assertSame(queue_status_policy::skipped_status(), (string)$item['status']);
        $this->assertSame('course.scaffold_course_content', (string)$item['settled_by']);
        $this->assertSame(['update_quiz', 'Buchungsoption anlegen'], $queuesvc->get_planned_placeholder_intents($threadid));
        $this->assertTrue($queuesvc->has_planned_placeholders($threadid));
        $this->assertSame('queued', (string)$queuesvc->get_queue_item($threadid, (string)$real['queue_item_id'])['status']);
        $updateitem = $queuesvc->get_queue_item($threadid, (string)$update['queue_item_id']);
        $this->assertSame('update_quiz', (string)$updateitem['input']['intent']);
        $this->assertSame(
            queue_status_policy::planned_status(),
            (string)$queuesvc->get_queue_item($threadid, (string)$option['queue_item_id'])['status']
        );
    }

    /**
     * When the only planned step was the quiz, nothing is planned any more (no follow-up turn starts).
     */
    public function test_no_planned_step_left_after_the_quiz_step(): void {
        $this->setUser($this->teacher);
        [$store, , $threadid] = $this->build_runtime();
        $threadid = (int)$threadid;
        $queuesvc = new queue_manager($store);
        $queuesvc->enqueue_placeholder($threadid, 0, 0, 'course.add_quiz');

        $queuesvc->skip_planned_placeholders_matching($threadid, [scaffold_course_content_skill::PLANNED_QUIZ_STEP], 'x');

        $this->assertFalse($queuesvc->has_planned_placeholders($threadid));
        $this->assertSame([], $queuesvc->get_planned_placeholder_intents($threadid));
    }

    /**
     * No pattern, no thread or an invalid pattern changes nothing.
     */
    public function test_nothing_changes_without_a_usable_pattern(): void {
        $this->setUser($this->teacher);
        [$store, , $threadid] = $this->build_runtime();
        $threadid = (int)$threadid;
        $queuesvc = new queue_manager($store);
        $queuesvc->enqueue_placeholder($threadid, 0, 0, 'add_quiz');

        $this->assertSame([], $queuesvc->skip_planned_placeholders_matching($threadid, [], 'x'));
        $this->assertSame([], $queuesvc->skip_planned_placeholders_matching(0, ['/quiz/'], 'x'));
        $this->assertSame([], $queuesvc->skip_planned_placeholders_matching($threadid, ['/(unclosed/'], 'x'));
        $this->assertSame(['add_quiz'], $queuesvc->get_planned_placeholder_intents($threadid));
    }

    /**
     * The pattern of the scaffold takes the quiz intents the selector writes and no other step.
     *
     * The matching list is the distinct quiz intents in the planned steps on the test VM (01.12.2026).
     */
    public function test_scaffold_pattern_matches_the_quiz_intents_only(): void {
        $pattern = scaffold_course_content_skill::PLANNED_QUIZ_STEP;
        $quizintents = [
            'add_quiz', 'course.add_quiz', 'add a quiz with five questions', 'add a quiz with 5 questions',
            'add quiz with 5 questions', 'add quiz', 'create a quiz with 5 questions', 'add_quiz_with_5_questions',
            'Add a final quiz',
        ];
        foreach ($quizintents as $intent) {
            $this->assertSame(1, preg_match($pattern, $intent), $intent);
        }
        $otherintents = [
            'update_quiz', 'course.update_quiz', 'question.generate_questions', 'add_activity',
            'scaffold course content with chapters and quiz', 'create_course', 'add quizzes later', '',
        ];
        foreach ($otherintents as $intent) {
            $this->assertSame(0, preg_match($pattern, $intent), $intent);
        }
    }
}
