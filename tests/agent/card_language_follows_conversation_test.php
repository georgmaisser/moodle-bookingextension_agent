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
 * A confirmation card and its commands are in the language of the conversation.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use bookingextension_agent\local\wizard\services\language_policy_service;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/abstract_agent_testcase.php');
require_once(__DIR__ . '/scripted_llm_trait.php');

/**
 * Wunderbyte-GmbH/Wunderbyte-GmbH#2616 (Praxissuite, 25.11.2026): in German conversations 94 of 580 confirmation cards
 * carried the English note line ("Note: this will be carried out in: ...") under a German sentence, and their commands
 * went out with outputlang en, so chapters and quiz questions came in English. In every one of them the selector had
 * judged the user's message as German. The language of a card was taken from the step that builds the parameters: its
 * lang is no judgement of the user's message (L45 URT-3) and its contract does not define one (#2546).
 *
 * Pinned here: the language of a card, of the commands under it and of the result is the conversation's, the one the
 * synchronizer's reply already uses (the selector's judgement, kept while the user answers something waiting). Where
 * no language of the conversation is known, the order stays as it was.
 *
 * @group bookingextension_agent
 * @group bookingextension_agent_agent
 * @covers \bookingextension_agent\local\wizard\agent_runtime
 * @covers \bookingextension_agent\local\wizard\services\language_policy_service
 */
final class card_language_follows_conversation_test extends abstract_agent_testcase {
    use scripted_llm_trait;

    /**
     * Provider, capabilities and a page to rename. The profile of the user is English, as the construction step says:
     * only the selector knows that the conversation is German.
     */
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
        global $DB;
        $DB->set_field('user', 'lang', 'en', ['id' => $this->teacher->id]);
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'name' => 'Untitled page']);
    }

    /**
     * Release the scripted planner.
     */
    protected function tearDown(): void {
        $this->clear_scripted_planner();
        parent::tearDown();
    }

    /**
     * Run a callback with a minimal German language pack installed. PHPUnit ships only "en" and get_string() falls
     * back to English for a missing pack, which would hide the language of the note line. The plugin's own lang/de
     * files are used once the pack exists; the pack is removed afterwards.
     *
     * @param callable $callback
     */
    private function with_german_pack(callable $callback): void {
        global $CFG;
        $dir = $CFG->langotherroot . '/de';
        $created = !is_dir($dir);
        if ($created) {
            make_writable_directory($dir);
            file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Deutsch';\n"
                . "\$string['parentlanguage'] = '';\n");
            get_string_manager()->reset_caches();
        }
        try {
            $callback();
        } finally {
            if ($created) {
                remove_dir($dir);
                get_string_manager()->reset_caches();
            }
        }
    }

    /**
     * A selector output that chooses the skill and states the language of the user's message.
     *
     * @param string $userlang '' for a selector that states no language.
     * @return string
     */
    private function selector(string $userlang): string {
        $output = [
            'response_type' => 'skill_call',
            'commands' => [['skill' => 'course.update_activity', 'input' => []]],
            'planned_steps' => [],
            'next_step_intent' => '',
            'message' => '',
        ];
        if ($userlang !== '') {
            $output['lang'] = $userlang;
            $output['user_lang'] = $userlang;
        }
        return json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The construction step of the helper states lang en and user_lang en, as in the recorded cards.
     *
     * @return string
     */
    private function construction_in_english(): string {
        return $this->constructor_confirmation_request('course.update_activity', [
            'activityquery' => 'Untitled page',
            'name' => 'Programmübersicht',
        ]);
    }

    /**
     * Assert the language of a card: of the result and of every command under it, and of the note line when there is one.
     *
     * @param string $expected
     * @param array $result
     */
    private function assert_card_language(string $expected, array $result): void {
        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode($result['message'] ?? ''));
        $this->assertSame($expected, (string)($result['lang'] ?? ''), 'the language of the result');
        $commands = array_values(array_filter((array)($result['commands'] ?? []), 'is_array'));
        $this->assertNotEmpty($commands);
        foreach ($commands as $command) {
            // Not every command shows the language it was prepared with; where it does, it is the card's.
            $told = (string)($command['input']['outputlang'] ?? $expected);
            $this->assertSame($expected, $told, 'the language a skill is told');
        }
        $notes = ['de' => 'Hinweis: Dies wird ausgeführt in', 'en' => 'Note: this will be carried out in'];
        foreach ($notes as $lang => $note) {
            if ($lang === $expected) {
                $this->assertStringContainsString($note, (string)($result['message'] ?? ''), 'the note line of the card');
            } else {
                $this->assertStringNotContainsString($note, (string)($result['message'] ?? ''));
            }
        }
    }

    /**
     * The selector says German, the construction step says English: the card is German.
     */
    public function test_a_card_is_in_the_language_of_the_conversation(): void {
        $this->setUser($this->teacher);
        $_POST['sesskey'] = sesskey();
        [$store, $runtime, $threadid] = $this->build_runtime();
        $this->install_scripted_planner([$this->selector('de'), $this->construction_in_english()]);

        $this->with_german_pack(function () use ($store, $runtime, $threadid): void {
            $result = $this->chat(
                'Benenne die Seite "Untitled page" in "Programmübersicht" um.',
                (int)$threadid,
                $store,
                $runtime
            );
            $this->assert_card_language('de', $result);
        });
        $this->assertSame('de', (string)$store->get_thread_metadata_value(
            (int)$threadid,
            language_policy_service::THREAD_REPLY_LANGUAGE_KEY
        ));
    }

    /**
     * The answer to a question keeps the language of the conversation, whatever the selector says about a short answer.
     */
    public function test_a_card_after_an_answer_keeps_the_language_of_the_conversation(): void {
        $this->setUser($this->teacher);
        $_POST['sesskey'] = sesskey();
        [$store, $runtime, $threadid] = $this->build_runtime();
        $this->install_scripted_planner([
            $this->selector('de'),
            $this->constructor_clarification('Wie soll die Seite heißen?'),
            $this->selector('en'),
            $this->construction_in_english(),
        ]);

        $this->with_german_pack(function () use ($store, $runtime, $threadid): void {
            $question = $this->chat('Benenne die Seite "Untitled page" um.', (int)$threadid, $store, $runtime);
            $this->assertSame('clarification', (string)($question['response_type'] ?? ''));
            $result = $this->chat('Programmübersicht', (int)$threadid, $store, $runtime);
            $this->assert_card_language('de', $result);
        });
    }

    /**
     * Unchanged: where the selector states no language and the thread has none, the order is as before and the
     * language of the construction step applies.
     */
    public function test_without_a_language_of_the_conversation_the_order_stays(): void {
        $this->setUser($this->teacher);
        $_POST['sesskey'] = sesskey();
        [$store, $runtime, $threadid] = $this->build_runtime();
        $this->install_scripted_planner([$this->selector(''), $this->construction_in_english()]);

        $result = $this->chat('Rename the "Untitled page" to "Programmübersicht".', (int)$threadid, $store, $runtime);

        $this->assert_card_language('en', $result);
    }
}
