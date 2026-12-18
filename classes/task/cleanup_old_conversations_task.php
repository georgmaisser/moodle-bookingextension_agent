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
use bookingextension_agent\local\wizard\conversation_store;
use core\task\scheduled_task;

/**
 * Scheduled task: delete the conversations whose last activity is older than the retention period.
 *
 * A conversation is a thread with its messages, its runs and the pseudonym map of the anonymizer, which holds the
 * real names behind the tokens. Without this task they were kept forever (storage limitation, Art. 5(1)(e) GDPR,
 * Wunderbyte-GmbH/Wunderbyte-GmbH#2585). The retention is the conversation_retention_days setting; 0 keeps them.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_old_conversations_task extends scheduled_task {
    /** Retention in days when the setting is unset. */
    private const DEFAULT_RETENTION_DAYS = 90;

    /**
     * Get the name of this scheduled task.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_cleanup_old_conversations', 'bookingextension_agent');
    }

    /**
     * Execute the task.
     */
    public function execute(): void {
        $days = retention_setting::days('conversation_retention_days', self::DEFAULT_RETENTION_DAYS);
        if ($days === 0) {
            mtrace('Conversations are kept forever (retention: 0 days).');
            return;
        }

        $deleted = (new conversation_store())->purge_inactive_threads($days);
        mtrace("Deleted {$deleted} conversation(s) without activity for more than {$days} days.");
    }
}
