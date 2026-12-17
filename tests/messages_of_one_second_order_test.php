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
use context_user;
use bookingextension_agent\local\wizard\conversation_store;

/**
 * Messages of one conversation that carry the same second come back in the order they were stored.
 *
 * A reply sent right after a question carries the question's second. Ordered by the second alone the database
 * may hand the reply back before the question; the engine then takes the question for the last message and does
 * not put the reply into the command the question was about (Praxissuite, run of 16.12.2026, five conversations).
 *
 * @package    bookingextension_agent
 * @category   test
 * @covers     \bookingextension_agent\local\wizard\conversation_store
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class messages_of_one_second_order_test extends advanced_testcase {
    /**
     * Question and reply of the same second: the reply is the last message.
     */
    public function test_messages_of_one_second_keep_the_order_they_were_stored_in(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $store = new conversation_store();
        $threadid = (int)$store->get_or_create_thread((int)$user->id, (int)context_user::instance($user->id)->id)->id;

        $request = $store->add_message($threadid, 'user', 'Wie sieht die Warteliste aus?');
        $question = $store->add_message($threadid, 'assistant', 'In welcher Buchungsaktivität?');
        $reply = $store->add_message($threadid, 'user', 'ai');
        // One second for all three, as when the reply is sent at once.
        $DB->set_field('bx_agent_ai_messages', 'timecreated', 1766000000, ['threadid' => $threadid]);
        // The database is free in the order of rows with equal sort keys. Writing the first two rows again puts
        // them behind the reply on disk, which is the order a query without a second key tends to return.
        $DB->set_field('bx_agent_ai_messages', 'content', 'Wie sieht die Warteliste bei uns aus?', ['id' => $request]);
        $DB->set_field('bx_agent_ai_messages', 'content', 'In welcher Buchungsaktivität soll ich suchen?', ['id' => $question]);

        $messages = $store->get_messages($threadid);

        $this->assertSame(
            [$request, $question, $reply],
            array_map(static fn($message): int => (int)$message->id, $messages)
        );
        $last = end($messages);
        $this->assertSame('user', (string)$last->role);
        $this->assertSame('ai', (string)$last->content);
    }
}
