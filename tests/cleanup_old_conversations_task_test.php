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
use bookingextension_agent\task\cleanup_old_conversations_task;

/**
 * The conversation cleanup deletes a conversation (thread, messages, runs and the pseudonym map in the thread) once
 * its last activity is older than conversation_retention_days; 0 keeps everything
 * (Wunderbyte-GmbH/Wunderbyte-GmbH#2585).
 *
 * @package    bookingextension_agent
 * @category   test
 * @covers     \bookingextension_agent\task\cleanup_old_conversations_task
 * @covers     \bookingextension_agent\local\wizard\conversation_store
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cleanup_old_conversations_task_test extends advanced_testcase {
    /** @var string Metadata key of the pseudonym map (privacy_anonymizer::TOKEN_MAP_METADATA_KEY). */
    private const ANON_MAP_KEY = 'privacy_anon_map';

    /** @var string A real name that only the pseudonym map of a conversation holds. */
    private const REAL_NAME = 'Annemarie Testperson';

    /**
     * Create a conversation with one message, one run and a pseudonym map, all $agedays old.
     *
     * The thread, its message and its run are written through the store, then dated back: the store stamps
     * them with the current time.
     *
     * @param int $agedays Age of the thread, the message and the run.
     * @param string $channel Empty for a chat thread, otherwise a channel ('mcp', 'mcp:<session>').
     * @return int Thread id.
     */
    private function create_conversation(int $agedays, string $channel = ''): int {
        global $DB;

        $store = new conversation_store();
        $user = $this->getDataGenerator()->create_user();
        $contextid = (int)\context_system::instance()->id;
        $thread = $channel === ''
            ? $store->get_or_create_thread((int)$user->id, $contextid)
            : $store->get_or_create_channel_thread((int)$user->id, $contextid, $channel);
        $threadid = (int)$thread->id;

        $store->set_thread_metadata_value($threadid, self::ANON_MAP_KEY, [
            'nextid' => 2,
            'entries' => ['ANON_USER_1' => ['original' => self::REAL_NAME, 'type' => 'person']],
        ]);
        $store->add_message($threadid, 'user', 'Book ANON_USER_1 into the course.');
        $store->create_run($threadid, (int)$user->id, $contextid, hash('sha256', 'run' . $threadid), []);

        $then = time() - ($agedays * DAYSECS);
        $DB->set_field('bx_agent_ai_threads', 'timemodified', $then, ['id' => $threadid]);
        $DB->set_field('bx_agent_ai_messages', 'timecreated', $then, ['threadid' => $threadid]);
        $DB->set_field('bx_agent_ai_runs', 'timemodified', $then, ['threadid' => $threadid]);

        return $threadid;
    }

    /**
     * Whether any row of the conversation is still stored.
     *
     * @param int $threadid
     * @return bool
     */
    private function conversation_exists(int $threadid): bool {
        global $DB;

        return $DB->record_exists('bx_agent_ai_threads', ['id' => $threadid])
            || $DB->record_exists('bx_agent_ai_messages', ['threadid' => $threadid])
            || $DB->record_exists('bx_agent_ai_runs', ['threadid' => $threadid]);
    }

    /**
     * Run the task and discard its log output.
     */
    private function run_task(): void {
        ob_start();
        (new cleanup_old_conversations_task())->execute();
        ob_end_clean();
    }

    /**
     * An old conversation goes completely: thread, messages, runs and its pseudonym map. A recent one stays whole.
     */
    public function test_old_conversation_is_deleted_and_recent_one_stays(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('conversation_retention_days', '90', 'bookingextension_agent');
        $old = $this->create_conversation(100);
        $recent = $this->create_conversation(10);

        $this->run_task();

        $this->assertFalse($this->conversation_exists($old));
        $this->assertTrue($DB->record_exists('bx_agent_ai_threads', ['id' => $recent]));
        $this->assertSame(1, $DB->count_records('bx_agent_ai_messages', ['threadid' => $recent]));
        $this->assertSame(1, $DB->count_records('bx_agent_ai_runs', ['threadid' => $recent]));

        // The real name behind the token was only in the pseudonym maps: only the recent conversation still has it.
        $store = new conversation_store();
        $map = $store->get_thread_metadata_value($recent, self::ANON_MAP_KEY);
        $this->assertSame(self::REAL_NAME, $map['entries']['ANON_USER_1']['original']);
        $like = $DB->sql_like('metadatajson', ':name');
        $this->assertSame(1, $DB->count_records_select('bx_agent_ai_threads', $like, ['name' => '%' . self::REAL_NAME . '%']));
    }

    /**
     * A thread that looks old by its own time but has a recent message or a recent run is still in use and stays.
     */
    public function test_recent_message_or_run_keeps_the_conversation(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('conversation_retention_days', '90', 'bookingextension_agent');
        $withmessage = $this->create_conversation(100);
        $DB->set_field('bx_agent_ai_messages', 'timecreated', time() - DAYSECS, ['threadid' => $withmessage]);
        $withrun = $this->create_conversation(100);
        $DB->set_field('bx_agent_ai_runs', 'timemodified', time() - DAYSECS, ['threadid' => $withrun]);

        $this->run_task();

        $this->assertTrue($this->conversation_exists($withmessage));
        $this->assertTrue($this->conversation_exists($withrun));
    }

    /**
     * Archived chat threads and MCP channel threads are conversations too.
     */
    public function test_archived_and_channel_threads_are_deleted(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('conversation_retention_days', '90', 'bookingextension_agent');
        $archived = $this->create_conversation(100);
        $DB->set_field('bx_agent_ai_threads', 'status', 'archived', ['id' => $archived]);
        $mcp = $this->create_conversation(100, 'mcp');
        $mcpsession = $this->create_conversation(100, 'mcp:session');

        $this->run_task();

        $this->assertFalse($this->conversation_exists($archived));
        $this->assertFalse($this->conversation_exists($mcp));
        $this->assertFalse($this->conversation_exists($mcpsession));
    }

    /**
     * A retention of 0 keeps every conversation, also very old ones.
     */
    public function test_zero_keeps_everything(): void {
        $this->resetAfterTest();

        set_config('conversation_retention_days', '0', 'bookingextension_agent');
        $old = $this->create_conversation(1000);

        $this->run_task();

        $this->assertTrue($this->conversation_exists($old));
    }

    /**
     * An unset setting uses the default of 90 days.
     */
    public function test_unset_setting_uses_default(): void {
        $this->resetAfterTest();

        unset_config('conversation_retention_days', 'bookingextension_agent');
        $old = $this->create_conversation(100);
        $recent = $this->create_conversation(80);

        $this->run_task();

        $this->assertFalse($this->conversation_exists($old));
        $this->assertTrue($this->conversation_exists($recent));
    }

    /**
     * The debug log keeps its own retention: the conversation cleanup leaves its rows to cleanup_old_llm_debug_task.
     */
    public function test_debug_log_follows_its_own_setting(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('conversation_retention_days', '90', 'bookingextension_agent');
        $old = $this->create_conversation(100);
        $debugid = $DB->insert_record('bx_agent_ai_llm_debug', (object)[
            'threadid' => $old,
            'userid' => 2,
            'contextid' => \context_system::instance()->id,
            'source' => 'test',
            'requesttext' => 'request',
            'responsetext' => 'response',
            'success' => 1,
            'timecreated' => time() - (100 * DAYSECS),
        ]);

        $this->run_task();

        $this->assertFalse($this->conversation_exists($old));
        $this->assertTrue($DB->record_exists('bx_agent_ai_llm_debug', ['id' => $debugid]));
    }
}
