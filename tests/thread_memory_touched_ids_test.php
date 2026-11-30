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
 * A skill can look up what its conversation created.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use advanced_testcase;
use context_course;
use context_system;
use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\services\conversation_thread_memory;
use bookingextension_agent\local\wizard\services\execution_observation_ledger;

/**
 * A skill can look up what its conversation created (Wunderbyte-GmbH#2898, second stage).
 *
 * The observation ledger keeps what the steps of a thread declared as touched. Skills reach thread data through the
 * contract thread_memory (base_skill::thread_memory()), by user and context; it now also answers which objects of
 * one kind the active thread there created, updated or deleted. Where no thread is found the answer is an empty
 * list that is marked incomplete, so that a skill does not conclude that something is not the conversation's work.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \bookingextension_agent\local\wizard\services\conversation_thread_memory
 */
final class thread_memory_touched_ids_test extends advanced_testcase {
    /**
     * The active thread of the user and context answers; another context or another user finds nothing.
     */
    public function test_the_active_thread_of_user_and_context_answers(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $adminid = (int)get_admin()->id;
        $other = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $coursectx = (int)context_course::instance($course->id)->id;
        $systemctx = (int)context_system::instance()->id;
        $store = new conversation_store();
        $threadid = (int)$store->get_or_create_thread($adminid, $coursectx)->id;

        (new execution_observation_ledger($store))->append_from_results($threadid, [
            ['skill' => 'course.scaffold_course_content', 'status' => 'executed', 'observation_full' => 'Content created.'],
        ], ['run_id' => 1, execution_observation_ledger::RESULT_TOUCHED_OBJECTS => [
            0 => ['groups' => [['type' => 'core:course_module', 'action' => 'created', 'ids' => [812, 813]]], 'complete' => true],
        ]]);
        $memory = new conversation_thread_memory($store);

        $this->assertSame(
            ['ids' => [812, 813], 'complete' => true],
            $memory->get_touched_ids($adminid, $coursectx, 'core:course_module', 'created')
        );
        $this->assertSame(
            ['ids' => [], 'complete' => true],
            $memory->get_touched_ids($adminid, $coursectx, 'core:course_module', 'deleted'),
            'the thread is known, it declared nothing of this kind'
        );
        $this->assertSame(
            ['ids' => [], 'complete' => false],
            $memory->get_touched_ids($adminid, $systemctx, 'core:course_module', 'created'),
            'no thread of this user in that context'
        );
        $this->assertSame(
            ['ids' => [], 'complete' => false],
            $memory->get_touched_ids((int)$other->id, $coursectx, 'core:course_module', 'created'),
            'another user has no part in this thread'
        );
    }
}
