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

declare(strict_types=1);

namespace bookingextension_agent\task;

use bookingextension_agent\local\wizard\config\retention_setting;
use bookingextension_agent\local\wizard\services\user_memory_service;
use core\task\scheduled_task;

/**
 * Scheduled task: delete the memories users saved once they were not changed for the retention period.
 *
 * The user saved a memory on purpose, so it has its own setting, memory_retention_days, separate from the
 * conversation retention. Its default, 0, keeps the memories (Wunderbyte-GmbH/Wunderbyte-GmbH#2585).
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_old_user_memories_task extends scheduled_task {
    /**
     * Get the name of this scheduled task.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_cleanup_old_user_memories', 'bookingextension_agent');
    }

    /**
     * Execute the task.
     */
    public function execute(): void {
        $days = retention_setting::days('memory_retention_days', 0);
        if ($days === 0) {
            mtrace('Memories are kept forever (retention: 0 days).');
            return;
        }

        $deleted = (new user_memory_service())->purge_old($days);
        mtrace("Deleted {$deleted} memory(s) not changed for more than {$days} days.");
    }
}
