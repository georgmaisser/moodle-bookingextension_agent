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
use bookingextension_agent\local\wizard\services\user_memory_service;
use bookingextension_agent\task\cleanup_old_user_memories_task;

/**
 * The memory cleanup deletes the memories a user saved once they were not changed for memory_retention_days. The
 * user saved them on purpose, so the setting is separate from the conversation retention and its default, 0, keeps
 * them (Wunderbyte-GmbH/Wunderbyte-GmbH#2585).
 *
 * @package    bookingextension_agent
 * @category   test
 * @covers     \bookingextension_agent\task\cleanup_old_user_memories_task
 * @covers     \bookingextension_agent\local\wizard\services\user_memory_service
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cleanup_old_user_memories_task_test extends advanced_testcase {
    /**
     * Save a memory through the service and date it back.
     *
     * @param int $userid
     * @param string $text
     * @param int $createddaysago Age of timecreated.
     * @param int $modifieddaysago Age of timemodified.
     * @return int Memory id.
     */
    private function create_memory(int $userid, string $text, int $createddaysago, int $modifieddaysago): int {
        global $DB;

        $result = (new user_memory_service())->add($userid, $text);
        $this->assertSame('ok', $result['status']);
        $id = (int)$result['id'];
        $DB->update_record(user_memory_service::TABLE, (object)[
            'id' => $id,
            'timecreated' => time() - ($createddaysago * DAYSECS),
            'timemodified' => time() - ($modifieddaysago * DAYSECS),
        ]);

        return $id;
    }

    /**
     * Run the task and discard its log output.
     */
    private function run_task(): void {
        ob_start();
        (new cleanup_old_user_memories_task())->execute();
        ob_end_clean();
    }

    /**
     * A memory not changed for longer than the retention is deleted; a recent one, and one changed recently,
     * stay.
     */
    public function test_old_memory_is_deleted_and_recent_ones_stay(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('memory_retention_days', '365', 'bookingextension_agent');
        $user = $this->getDataGenerator()->create_user();
        $old = $this->create_memory((int)$user->id, 'Answer me in German.', 400, 400);
        $recent = $this->create_memory((int)$user->id, 'Show dates as day.month.year.', 30, 30);
        $changed = $this->create_memory((int)$user->id, 'Keep answers short.', 400, 30);

        $this->run_task();

        $this->assertFalse($DB->record_exists(user_memory_service::TABLE, ['id' => $old]));
        $this->assertTrue($DB->record_exists(user_memory_service::TABLE, ['id' => $recent]));
        $this->assertTrue($DB->record_exists(user_memory_service::TABLE, ['id' => $changed]));
    }

    /**
     * An unset setting uses the default, 0: every memory stays, also very old ones.
     */
    public function test_default_keeps_every_memory(): void {
        global $DB;
        $this->resetAfterTest();

        unset_config('memory_retention_days', 'bookingextension_agent');
        $user = $this->getDataGenerator()->create_user();
        $old = $this->create_memory((int)$user->id, 'Answer me in German.', 3000, 3000);

        $this->run_task();

        $this->assertTrue($DB->record_exists(user_memory_service::TABLE, ['id' => $old]));
    }

    /**
     * An explicit 0 keeps every memory.
     */
    public function test_zero_keeps_every_memory(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('memory_retention_days', '0', 'bookingextension_agent');
        $user = $this->getDataGenerator()->create_user();
        $old = $this->create_memory((int)$user->id, 'Answer me in German.', 3000, 3000);

        $this->run_task();

        $this->assertTrue($DB->record_exists(user_memory_service::TABLE, ['id' => $old]));
    }

    /**
     * The conversation retention does not reach the memories.
     */
    public function test_conversation_retention_does_not_delete_memories(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('memory_retention_days', '0', 'bookingextension_agent');
        set_config('conversation_retention_days', '1', 'bookingextension_agent');
        $user = $this->getDataGenerator()->create_user();
        $old = $this->create_memory((int)$user->id, 'Answer me in German.', 400, 400);

        ob_start();
        (new \bookingextension_agent\task\cleanup_old_conversations_task())->execute();
        ob_end_clean();

        $this->assertTrue($DB->record_exists(user_memory_service::TABLE, ['id' => $old]));
    }
}
