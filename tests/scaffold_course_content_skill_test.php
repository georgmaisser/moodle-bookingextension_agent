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
use bookingextension_agent\local\wizard\services\execution_observation_ledger;
use bookingextension_agent\local\wizard\services\llm\llm_call_service;
use context_course;

/**
 * Contract and behaviour tests for course.scaffold_course_content.
 *
 * Content generation is scripted through llm_call_service::set_test_responder(), so the
 * whole scaffold (sections, pages) runs deterministically without a provider.
 *
 * @package    bookingextension_agent
 * @category   test
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \bookingextension_agent\local\wizard\course\skills\scaffold_course_content_skill
 * @covers     \bookingextension_agent\local\wizard\services\course\course_content_generation_service
 */
final class scaffold_course_content_skill_test extends advanced_testcase {
    /**
     * Reset the scripted responder after every test.
     */
    protected function tearDown(): void {
        llm_call_service::set_test_responder(null);
        parent::tearDown();
    }

    /**
     * Contract: R2 mutating course-scoped skill with section+activity gates and course targeting.
     */
    public function test_contract_shape(): void {
        $skill = new scaffold_course_content_skill();

        $this->assertSame('course.scaffold_course_content', $skill->get_name());
        $this->assertFalse($skill->is_read_only());
        $this->assertSame(CONTEXT_COURSE, $skill->get_required_context_level());
        $this->assertTrue($skill->supports_target_context());
        $this->assertSame(
            ['moodle/course:update', 'moodle/course:manageactivities'],
            $skill->get_required_native_capabilities()
        );

        $structure = $skill->check_structure([]);
        $this->assertFalse($structure['valid']);
    }

    /**
     * G2b: with NO structure parameter in the input, preflight asks the ONE consolidated
     * structure question (deterministic trigger, never lexical).
     */
    public function test_preflight_asks_structure_question_when_no_structure_given(): void {
        $env = $this->setup_course();

        $result = (new scaffold_course_content_skill())->preflight(
            ['topic' => 'Das Leben der Wikinger'],
            $env['contextid'],
            $env['userid']
        )->to_array();

        $this->assertNotSame('pass', $result['status']);
        $this->assertContains('SCAFFOLD_STRUCTURE_REQUIRED', (array)($result['issue_codes'] ?? []));
    }

    /**
     * Any explicit structure parameter suppresses the question — even "just the chapter count".
     */
    public function test_preflight_passes_with_explicit_structure(): void {
        $env = $this->setup_course();

        $dto = (new scaffold_course_content_skill())->preflight(
            ['topic' => 'Das Leben der Wikinger', 'chapters' => 2],
            $env['contextid'],
            $env['userid']
        );

        $this->assertSame('pass', $dto->to_array()['status'], json_encode($dto->issues));
        $this->assertSame(2, (int)$dto->preparedinput['chapters']);
        $this->assertFalse((bool)$dto->preparedinput['practicequizzes']);
        $this->assertFalse((bool)$dto->preparedinput['finalquiz']);
    }

    /**
     * Wave 32 (SCC-2 L43, thread 13306): a chapter count that is not a number (the construction sent chapters=true)
     * keeps the documented default instead of becoming a one-chapter course through an (int) cast.
     */
    public function test_a_non_numeric_chapter_count_keeps_the_default(): void {
        $env = $this->setup_course();

        $dto = (new scaffold_course_content_skill())->preflight(
            ['topic' => 'Das Leben der Wikinger', 'chapters' => true],
            $env['contextid'],
            $env['userid']
        );

        $this->assertSame('pass', $dto->to_array()['status'], json_encode($dto->issues));
        $this->assertSame(4, (int)$dto->preparedinput['chapters']);
    }

    /**
     * Wave 32 (SCC-1 L39/L43, SCC-4 L33): the example shows the shape only. Its chapters 4, finalquiz true and
     * quizquestions 5 were copied into constructions whose user gave none of them, which skipped the structure
     * question and the question-count question (B4).
     */
    public function test_example_input_carries_no_structure_value(): void {
        $example = (new scaffold_course_content_skill())->get_example_input();

        foreach (['chapters', 'practicequizzes', 'finalquiz', 'quizquestions'] as $field) {
            $this->assertArrayNotHasKey($field, $example, $field . ' must not be copyable from the example');
        }
        $this->assertArrayHasKey('topic', $example);
    }

    /**
     * Wave 32: the constructor sees the first 160 characters of a field description. The quiz-count rule
     * ("leave out, the system asks") and the course-target rule used to lie behind that cut.
     */
    public function test_target_and_count_fields_keep_their_rule_inside_the_cut(): void {
        $properties = (new scaffold_course_content_skill())->get_schema()['properties'];

        foreach (['quizquestions', 'coursequery', 'courseid'] as $field) {
            $this->assertLessThanOrEqual(
                160,
                \core_text::strlen((string)$properties[$field]['description']),
                $field . ' fits the constructor prompt cut'
            );
        }
        $this->assertStringContainsString('leave out', (string)$properties['quizquestions']['description']);
        $this->assertStringContainsString('coursequery', (string)$properties['courseid']['description']);
    }

    /**
     * Wave 32 (SCC-4: create_course chosen for a named existing course in L35-L41 and L43): the card and the
     * create_course card fence each other; the selector window says the course already exists.
     */
    public function test_card_fences_course_creation(): void {
        $schema = (new scaffold_course_content_skill())->get_schema();
        $this->assertStringContainsString('course.create_course', (string)$schema['not']);

        $firstsentence = strtok((string)$schema['description'], '.');
        $this->assertStringContainsString('EXISTING', (string)$firstsentence);
        $this->assertLessThanOrEqual(240, \core_text::strlen((string)$firstsentence));

        $create = (new \bookingextension_agent\local\wizard\course\skills\create_course_skill())->get_schema();
        $this->assertStringContainsString('scaffold_course_content', (string)$create['not']);
    }

    /**
     * Moodle's auto-created announcements forum is an EXPECTED activity: a fresh course
     * containing only the news forum passes without any override (thread 586: the plain
     * count>0 check blocked the chain on every fresh course).
     */
    public function test_default_news_forum_does_not_block_scaffolding(): void {
        $env = $this->setup_course();
        $this->getDataGenerator()->create_module('forum', ['course' => $env['courseid'], 'type' => 'news']);

        $result = (new scaffold_course_content_skill())->preflight(
            ['topic' => 'Wikinger', 'chapters' => 2],
            $env['contextid'],
            $env['userid']
        )->to_array();

        $this->assertSame('pass', $result['status'], json_encode($result['issue_codes'] ?? []));
    }

    /**
     * A non-empty course soft-blocks once and passes with the override token.
     */
    public function test_non_empty_course_soft_blocks_until_override(): void {
        $env = $this->setup_course();
        $this->getDataGenerator()->create_module('page', ['course' => $env['courseid']]);

        $blocked = (new scaffold_course_content_skill())->preflight(
            ['topic' => 'Wikinger', 'chapters' => 2],
            $env['contextid'],
            $env['userid']
        )->to_array();
        $this->assertNotSame('pass', $blocked['status']);
        $this->assertContains(
            'SCAFFOLD_COURSE_NOT_EMPTY_CONFIRM_REQUIRED',
            (array)($blocked['issue_codes'] ?? [])
        );

        $confirmed = (new scaffold_course_content_skill())->preflight(
            ['topic' => 'Wikinger', 'chapters' => 2, 'override' => ['course_not_empty']],
            $env['contextid'],
            $env['userid']
        )->to_array();
        $this->assertSame('pass', $confirmed['status']);
    }

    /**
     * Execute builds the full anatomy from scripted generation output: named sections,
     * welcome + chapter + summary pages — exactly N+2 pages, nothing more (exact-N doctrine).
     */
    public function test_execute_builds_anatomy_from_scripted_generation(): void {
        global $DB;
        $env = $this->setup_course();

        // The responder receives ($actionclass, $prompt) and returns the raw content string;
        // outline vs. chapter calls are told apart by this skill's own deterministic prompt text.
        llm_call_service::set_test_responder(function (string $actionclass, string $prompt): string {
            if (str_contains($prompt, 'drafting the structure')) {
                return json_encode([
                    'welcometitle' => 'Willkommen bei den Wikingern',
                    'welcomehtml' => '<p>Willkommen!</p>',
                    'overviewhtml' => '<h3>Ziele</h3><p>Überblick.</p>',
                    'chapters' => [
                        ['title' => 'Alltag und Gesellschaft'],
                        ['title' => 'Seefahrt und Schiffe'],
                    ],
                    'summarytitle' => 'Zusammenfassung',
                    'summaryhtml' => '<p>Recap.</p>',
                ]);
            }
            return '<h3>Abschnitt</h3><p>' . str_repeat('Inhalt. ', 50) . '</p>';
        });

        $skill = new scaffold_course_content_skill();
        $dto = $skill->preflight(
            ['topic' => 'Das Leben der Wikinger', 'chapters' => 2],
            $env['contextid'],
            $env['userid']
        );
        $this->assertSame('pass', $dto->to_array()['status'], json_encode($dto->issues));

        $result = $skill->execute($dto->preparedinput, $env['contextid'], $env['userid']);

        $this->assertSame('executed', $result['status'], (string)($result['detail'] ?? ''));
        $this->assertStringNotContainsString('WARNINGS', (string)$result['detail']);

        $course = get_course($env['courseid']);
        $modinfo = get_fast_modinfo($course, $env['userid']);

        $pages = array_filter($modinfo->get_cms(), static fn($cm): bool => $cm->modname === 'page');
        $this->assertCount(4, $pages, 'welcome + 2 chapters + summary = exactly 4 pages');

        // Regression guard (Wunderbyte-GmbH#2201): the generated BODY must be persisted, not just
        // the module created — page_add_instance() drops the editor content when add_moduleinfo()
        // runs without a form, which shipped every agent-created page with an empty body.
        $allbodies = '';
        foreach ($pages as $cm) {
            $content = (string)$DB->get_field('page', 'content', ['id' => $cm->instance], MUST_EXIST);
            $this->assertNotSame('', trim($content), "page '{$cm->name}' was saved with an empty body");
            $allbodies .= $content;
        }
        $this->assertStringContainsString(
            'Inhalt.',
            $allbodies,
            'chapter bodies must contain the scripted generation output'
        );
        $quizzes = array_filter($modinfo->get_cms(), static fn($cm): bool => $cm->modname === 'quiz');
        $this->assertCount(0, $quizzes, 'no quizzes were requested');

        $sections = $modinfo->get_section_info_all();
        $this->assertGreaterThanOrEqual(4, count($sections));
        $this->assertSame('Willkommen bei den Wikingern', (string)$sections[0]->name);
        $this->assertSame('Alltag und Gesellschaft', (string)$sections[1]->name);
        $this->assertSame('Seefahrt und Schiffe', (string)$sections[2]->name);
        $this->assertSame('Zusammenfassung', (string)$sections[3]->name);

        $this->assertSame(2, (int)($result['produced_outputs']['chapters'] ?? 0));
    }

    /**
     * A failed outline call writes NOTHING (outline-first): the course stays empty.
     */
    public function test_failed_outline_writes_nothing(): void {
        $env = $this->setup_course();

        // The scripted seam cannot fail the call itself; an unparseable outline exercises the
        // same nothing-written guarantee (extract_json → null → error before any write).
        llm_call_service::set_test_responder(static function (): string {
            return 'this is not json';
        });

        $skill = new scaffold_course_content_skill();
        $dto = $skill->preflight(
            ['topic' => 'Wikinger', 'chapters' => 2],
            $env['contextid'],
            $env['userid']
        );
        $result = $skill->execute($dto->preparedinput, $env['contextid'], $env['userid']);

        $this->assertSame('error', $result['status']);
        $modinfo = get_fast_modinfo(get_course($env['courseid']), $env['userid']);
        $this->assertCount(0, $modinfo->get_cms(), 'a failed outline must not leave partial content');
    }

    /**
     * The skill is auto-discovered by the registry under its canonical name.
     */
    public function test_registry_discovers_the_skill(): void {
        $this->resetAfterTest();
        $registry = \bookingextension_agent\local\wizard\skill_registry::make_default();
        $this->assertInstanceOf(
            scaffold_course_content_skill::class,
            $registry->get_skill('course.scaffold_course_content')
        );
    }

    /**
     * Thread 12440 (Praxissuite K3-b, Wunderbyte-GmbH/Wunderbyte-GmbH#2888): the course holds only what this
     * conversation created before. The skill offers the choice between replacing it and adding next to it, as
     * two values for one field - not the plain "the course is not empty" of content that is someone else's.
     */
    public function test_content_of_this_conversation_gets_the_choice(): void {
        $env = $this->setup_course();
        $own = $this->create_pages($env['courseid'], 2);
        $this->declare_created($env, $own);

        $dto = (new scaffold_course_content_skill())->preflight(
            ['topic' => 'Wikinger', 'chapters' => 3],
            $env['contextid'],
            $env['userid']
        );

        $this->assertNotSame('pass', $dto->to_array()['status']);
        $this->assertSame(['SCAFFOLD_OWN_CONTENT_CHOICE_REQUIRED'], array_values((array)$dto->to_array()['issue_codes']));
        $issue = (array)$dto->issues[0];
        $this->assertSame('needs_clarification', $issue['severity']);
        $this->assertSame('existingcontent', $issue['field']);
        $this->assertSame(['replace', 'keep'], array_column((array)$issue['candidates'], 'id'));
    }

    /**
     * One activity that this conversation did not create makes the content someone else's: the question stays
     * the one it was, and a 'replace' in the input changes nothing about that.
     */
    public function test_content_of_someone_else_keeps_the_former_question(): void {
        $env = $this->setup_course();
        $pages = $this->create_pages($env['courseid'], 2);
        $this->declare_created($env, [$pages[0]]);

        foreach ([[], ['existingcontent' => 'replace']] as $extra) {
            $result = (new scaffold_course_content_skill())->preflight(
                ['topic' => 'Wikinger', 'chapters' => 3] + $extra,
                $env['contextid'],
                $env['userid']
            )->to_array();

            $this->assertNotSame('pass', $result['status']);
            $this->assertSame(
                ['SCAFFOLD_COURSE_NOT_EMPTY_CONFIRM_REQUIRED'],
                array_values((array)$result['issue_codes']),
                json_encode($extra)
            );
        }
    }

    /**
     * The choice 'keep' passes; the prepared command and the card say that the earlier content stays. The former
     * override of the "not empty" question counts as 'keep' as well.
     */
    public function test_keep_passes_and_the_card_says_what_stays(): void {
        $env = $this->setup_course();
        $own = $this->create_pages($env['courseid'], 2);
        $this->declare_created($env, $own);
        $skill = new scaffold_course_content_skill();

        foreach ([['existingcontent' => 'keep'], ['override' => ['course_not_empty']]] as $extra) {
            $dto = $skill->preflight(
                ['topic' => 'Wikinger', 'chapters' => 3, 'outputlang' => 'en'] + $extra,
                $env['contextid'],
                $env['userid']
            );

            $this->assertSame('pass', $dto->to_array()['status'], json_encode($dto->issues));
            $this->assertSame('keep', $dto->preparedinput['existingcontent']);
            $ids = array_map('intval', (array)$dto->preparedinput['existingcmids']);
            sort($ids);
            $this->assertSame($own, $ids);

            $rows = array_column((array)$skill->describe_proposed_action($dto->preparedinput)['rows'], 'value', 'label');
            $this->assertArrayHasKey('Existing content', $rows);
            $this->assertStringStartsWith('Stays: 2 activities', (string)$rows['Existing content']);
        }
    }

    /**
     * An empty course, or content of someone else that was confirmed, carries no statement on earlier content.
     */
    public function test_without_own_content_the_card_stays_as_it_was(): void {
        $env = $this->setup_course();
        $skill = new scaffold_course_content_skill();

        $empty = $skill->preflight(['topic' => 'Wikinger', 'chapters' => 2], $env['contextid'], $env['userid']);
        $this->assertSame('', $empty->preparedinput['existingcontent']);
        $this->assertSame([], $empty->preparedinput['existingcmids']);
        $labels = array_column((array)$skill->describe_proposed_action($empty->preparedinput)['rows'], 'label');
        $this->assertNotContains('Existing content', $labels);

        $this->create_pages($env['courseid'], 1);
        $foreign = $skill->preflight(
            ['topic' => 'Wikinger', 'chapters' => 2, 'override' => ['course_not_empty']],
            $env['contextid'],
            $env['userid']
        );
        $this->assertSame('pass', $foreign->to_array()['status']);
        $this->assertSame('', $foreign->preparedinput['existingcontent']);
    }

    /**
     * A module type that is never shown on the course page is no course content: Moodle 5.0 adds a question bank
     * module to a course when questions are imported, and a course counted as "not empty" for good after that.
     */
    public function test_a_module_that_is_never_displayed_is_no_course_content(): void {
        if (!defined('FEATURE_CAN_DISPLAY') || plugin_supports('mod', 'qbank', FEATURE_CAN_DISPLAY, true) !== false) {
            $this->markTestSkipped('This Moodle has no module type that is hidden from the course page.');
        }
        $env = $this->setup_course();
        $this->getDataGenerator()->create_module('qbank', ['course' => $env['courseid']]);

        $result = (new scaffold_course_content_skill())->preflight(
            ['topic' => 'Wikinger', 'chapters' => 2],
            $env['contextid'],
            $env['userid']
        )->to_array();

        $this->assertSame('pass', $result['status'], json_encode($result['issue_codes'] ?? []));
    }

    /**
     * The choice 'replace' (thread 12440: four chapters stood, three were wanted): the earlier content of the
     * conversation is removed, the new content is written, and what the conversation did not create stays.
     */
    public function test_replace_removes_the_earlier_content_of_the_conversation_only(): void {
        $env = $this->setup_course();
        // The recycle bin backs every module up before it is deleted, and the backup hook of any plugin of the site
        // runs in that. It is not what this test is about.
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $this->script_generation();
        $skill = new scaffold_course_content_skill();

        // First run, two chapters: welcome, two chapter pages, summary. The engine declares its result in the ledger.
        $first = $skill->execute(
            $skill->preflight(['topic' => 'Wikinger', 'chapters' => 2], $env['contextid'], $env['userid'])->preparedinput,
            $env['contextid'],
            $env['userid']
        );
        $this->assertSame('executed', $first['status'], (string)($first['detail'] ?? ''));
        $firstids = $this->declared_ids($first, 'created');
        $this->assertCount(4, $firstids);
        $this->declare_created($env, $firstids);

        // Second run in the same conversation: one chapter, replacing.
        $dto = $skill->preflight(
            ['topic' => 'Wikinger', 'chapters' => 1, 'existingcontent' => 'replace', 'outputlang' => 'en'],
            $env['contextid'],
            $env['userid']
        );
        $this->assertSame('pass', $dto->to_array()['status'], json_encode($dto->issues));
        $this->assertSame('replace', $dto->preparedinput['existingcontent']);
        $rows = array_column((array)$skill->describe_proposed_action($dto->preparedinput)['rows'], 'value', 'label');
        $this->assertStringStartsWith('Is removed first: 4 activities', (string)$rows['Existing content']);

        // A page of someone else that appears between the confirmation and the run is not in the ledger: it stays,
        // even when a prepared command names it.
        $foreign = $this->create_pages($env['courseid'], 1)[0];
        $prepared = $dto->preparedinput;
        $prepared['existingcmids'][] = $foreign;

        $second = $skill->execute($prepared, $env['contextid'], $env['userid']);

        $this->assertSame('executed', $second['status'], (string)($second['detail'] ?? ''));
        $this->assertSame($firstids, $this->declared_ids($second, 'deleted'), 'exactly the earlier content was removed');
        $secondids = $this->declared_ids($second, 'created');
        $this->assertCount(3, $secondids, 'welcome, one chapter, summary');
        $incourse = [];
        foreach (get_fast_modinfo(get_course($env['courseid']), $env['userid'])->get_cms() as $cm) {
            if (empty($cm->deletioninprogress)) {
                $incourse[] = (int)$cm->id;
            }
        }
        sort($incourse);
        $expected = array_merge($secondids, [$foreign]);
        sort($expected);
        $this->assertSame($expected, $incourse, 'the new content and the page of someone else, nothing of the first run');

        // The section that held the former summary lies behind the new structure and is empty: no former title on it.
        $sections = get_fast_modinfo(get_course($env['courseid']), $env['userid'])->get_section_info_all();
        $this->assertSame('Zusammenfassung', (string)$sections[2]->name, 'the new closing section');
        $this->assertSame('', (string)$sections[3]->name, 'the former closing section has its default name again');
    }

    /**
     * A replace whose new outline fails removes nothing (outline first).
     */
    public function test_a_failed_outline_removes_nothing(): void {
        $env = $this->setup_course();
        $own = $this->create_pages($env['courseid'], 2);
        $this->declare_created($env, $own);
        $skill = new scaffold_course_content_skill();
        $dto = $skill->preflight(
            ['topic' => 'Wikinger', 'chapters' => 1, 'existingcontent' => 'replace'],
            $env['contextid'],
            $env['userid']
        );
        llm_call_service::set_test_responder(static function (): string {
            return 'this is not json';
        });

        $result = $skill->execute($dto->preparedinput, $env['contextid'], $env['userid']);

        $this->assertSame('error', $result['status']);
        $incourse = array_map('intval', array_keys(get_fast_modinfo(get_course($env['courseid']), $env['userid'])->get_cms()));
        sort($incourse);
        $this->assertSame($own, $incourse);
    }

    /**
     * Thread 13276 (Praxissuite K3-b on the real model, 30.11.2026): the first request asked for a final quiz with
     * five questions, the correction named three chapters and nothing else, and the replaced course had no quiz.
     * A replacing command that names some structure takes over the rest from the run it replaces; what it gives,
     * an explicit false included, stays. Adding next to the earlier content takes nothing over, and neither does
     * a command that names no structure at all.
     */
    public function test_a_replacing_command_takes_over_what_it_leaves_out(): void {
        $env = $this->setup_course();
        $own = $this->create_pages($env['courseid'], 2);
        $this->declare_created($env, $own);
        $store = new conversation_store();
        $threadid = (int)$store->get_active_thread($env['userid'], $env['contextid'])->id;
        $store->set_thread_metadata_value($threadid, 'scaffold_structure_' . $env['courseid'], [
            'chapters' => 4, 'practicequizzes' => false, 'finalquiz' => true, 'quizquestions' => 5,
        ]);
        $skill = new scaffold_course_content_skill();
        $prepare = fn(array $input): array => $skill->preflight(
            ['topic' => 'Seidenstraße'] + $input,
            $env['contextid'],
            $env['userid']
        )->preparedinput;

        $replace = $prepare(['chapters' => 3, 'existingcontent' => 'replace', 'outputlang' => 'en']);
        $this->assertSame(3, $replace['chapters'], 'what the command gives stays');
        $this->assertTrue($replace['finalquiz'], 'the final quiz of the replaced run comes along');
        $this->assertSame(5, $replace['quizquestions']);
        $rows = array_column((array)$skill->describe_proposed_action($replace)['rows'], 'value', 'label');
        $this->assertSame('yes (graded), 5 questions', $rows['Final quiz'], 'and the card shows it with its questions');

        // Thread 13282: the correction arrived as topic and 'replace' alone. Nothing is taken over then; the skill
        // asks for the structure, as it does for every command that names none.
        $nostructure = $skill->preflight(
            ['topic' => 'Seidenstraße', 'existingcontent' => 'replace'],
            $env['contextid'],
            $env['userid']
        )->to_array();
        $this->assertSame(['SCAFFOLD_STRUCTURE_REQUIRED'], array_values((array)$nostructure['issue_codes']));

        $quizonly = $prepare(['finalquiz' => true, 'existingcontent' => 'replace']);
        $this->assertSame(4, $quizonly['chapters'], 'the chapters of the replaced run where the command names other structure');
        $this->assertSame(5, $quizonly['quizquestions']);

        $noquiz = $prepare(['chapters' => 3, 'finalquiz' => false, 'existingcontent' => 'replace']);
        $this->assertFalse($noquiz['finalquiz'], 'an explicit false is a value the command gives');

        $keep = $prepare(['chapters' => 3, 'existingcontent' => 'keep']);
        $this->assertFalse($keep['finalquiz'], 'adding next to the earlier content takes nothing over');
    }

    /**
     * A run leaves its structure in the conversation's thread, for a later command that replaces it.
     */
    public function test_a_run_remembers_its_structure_in_the_thread(): void {
        $env = $this->setup_course();
        $store = new conversation_store();
        $threadid = (int)$store->get_or_create_thread($env['userid'], $env['contextid'])->id;
        $this->script_generation();
        $skill = new scaffold_course_content_skill();

        $result = $skill->execute(
            $skill->preflight(['topic' => 'Wikinger', 'chapters' => 2], $env['contextid'], $env['userid'])->preparedinput,
            $env['contextid'],
            $env['userid']
        );

        $this->assertSame('executed', $result['status'], (string)($result['detail'] ?? ''));
        $this->assertSame(
            ['chapters' => 2, 'practicequizzes' => false, 'finalquiz' => false],
            $store->get_thread_metadata_value($threadid, 'scaffold_structure_' . $env['courseid'])
        );
    }

    /**
     * A removal that fails ends there: nothing new is written, the modules not yet removed stay, and the result
     * says how far it got.
     */
    public function test_a_failed_removal_stops_and_says_so(): void {
        global $DB;
        $env = $this->setup_course();
        set_config('coursebinenable', 0, 'tool_recyclebin');
        $own = $this->create_pages($env['courseid'], 2);
        $this->declare_created($env, $own);
        $this->script_generation();
        $skill = new class extends scaffold_course_content_skill {
            /** @var int Deletions asked for so far. */
            public int $deletions = 0;

            /**
             * The first module goes, the second one fails.
             *
             * @param int $cmid
             * @return void
             */
            protected function delete_course_module(int $cmid): void {
                $this->deletions++;
                if ($this->deletions > 1) {
                    throw new \coding_exception('the backup for the recycle bin failed');
                }
                parent::delete_course_module($cmid);
            }
        };
        $dto = $skill->preflight(
            ['topic' => 'Wikinger', 'chapters' => 1, 'existingcontent' => 'replace'],
            $env['contextid'],
            $env['userid']
        );
        $this->assertSame('pass', $dto->to_array()['status'], json_encode($dto->issues));

        $result = $skill->execute($dto->preparedinput, $env['contextid'], $env['userid']);

        $this->assertSame('error', $result['status']);
        $this->assertStringStartsWith('1 of 2 activities', (string)$result['detail']);
        $this->assertStringContainsString('No new content was written.', (string)$result['detail']);
        $this->assertArrayNotHasKey('touched_objects', $result);
        $left = array_map('intval', array_keys($DB->get_records('course_modules', ['course' => $env['courseid']], 'id')));
        $this->assertCount(1, $left, 'one earlier page is left, nothing new was written');
        $this->assertContains($left[0], $own);
        $shown = array_map('intval', array_keys(get_fast_modinfo(get_course($env['courseid']), $env['userid'])->get_cms()));
        $this->assertSame($left, $shown, 'the course shows what the database holds');
    }

    /**
     * A removal that fails at once changes nothing.
     */
    public function test_a_removal_that_fails_at_once_changes_nothing(): void {
        global $DB;
        $env = $this->setup_course();
        $own = $this->create_pages($env['courseid'], 2);
        $this->declare_created($env, $own);
        $this->script_generation();
        $skill = new class extends scaffold_course_content_skill {
            /**
             * No module can be deleted.
             *
             * @param int $cmid
             * @return void
             */
            protected function delete_course_module(int $cmid): void {
                throw new \coding_exception('the backup for the recycle bin failed');
            }
        };
        $dto = $skill->preflight(
            ['topic' => 'Wikinger', 'chapters' => 1, 'existingcontent' => 'replace'],
            $env['contextid'],
            $env['userid']
        );

        $result = $skill->execute($dto->preparedinput, $env['contextid'], $env['userid']);

        $this->assertSame('error', $result['status']);
        $this->assertStringStartsWith('Nothing was changed', (string)$result['detail']);
        $left = array_map('intval', array_keys($DB->get_records('course_modules', ['course' => $env['courseid']], 'id')));
        $this->assertSame($own, $left);
    }

    /**
     * The ids one group of a result's declaration names, sorted.
     *
     * @param array $result
     * @param string $action
     * @return int[]
     */
    private function declared_ids(array $result, string $action): array {
        $ids = [];
        foreach ((array)($result['touched_objects'] ?? []) as $group) {
            if (($group['action'] ?? '') === $action) {
                $ids = array_merge($ids, array_map('intval', (array)$group['ids']));
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Script the generation: an outline with as many chapters as asked for, and chapter text.
     *
     * @return void
     */
    private function script_generation(): void {
        llm_call_service::set_test_responder(function (string $actionclass, string $prompt): string {
            if (str_contains($prompt, 'drafting the structure')) {
                preg_match('/Number of content chapters: (\d+)/', $prompt, $m);
                $chapters = [];
                for ($i = 1; $i <= (int)($m[1] ?? 2); $i++) {
                    $chapters[] = ['title' => 'Kapitel ' . $i];
                }
                return json_encode([
                    'welcometitle' => 'Willkommen',
                    'welcomehtml' => '<p>Willkommen!</p>',
                    'overviewhtml' => '<p>Überblick.</p>',
                    'chapters' => $chapters,
                    'summarytitle' => 'Zusammenfassung',
                    'summaryhtml' => '<p>Recap.</p>',
                ]);
            }
            return '<h3>Abschnitt</h3><p>' . str_repeat('Inhalt. ', 50) . '</p>';
        });
    }

    /**
     * Create pages in the course and return their course module ids, sorted.
     *
     * @param int $courseid
     * @param int $count
     * @return int[]
     */
    private function create_pages(int $courseid, int $count): array {
        $cmids = [];
        for ($i = 0; $i < $count; $i++) {
            $cmids[] = (int)$this->getDataGenerator()->create_module('page', ['course' => $courseid])->cmid;
        }
        sort($cmids);
        return $cmids;
    }

    /**
     * Let the user's conversation in the course have created these course modules: an executed step of the
     * thread declared them, as the ledger stores it.
     *
     * @param array $env
     * @param int[] $cmids
     * @return void
     */
    private function declare_created(array $env, array $cmids): void {
        $store = new conversation_store();
        $threadid = (int)$store->get_or_create_thread($env['userid'], $env['contextid'])->id;
        (new execution_observation_ledger($store))->append_from_results($threadid, [
            ['skill' => 'course.scaffold_course_content', 'status' => 'executed', 'observation_full' => 'Content created.'],
        ], ['run_id' => 1, execution_observation_ledger::RESULT_TOUCHED_OBJECTS => [
            0 => ['groups' => [['type' => 'core:course_module', 'action' => 'created', 'ids' => $cmids]], 'complete' => true],
        ]]);
    }

    /**
     * Create an empty course and return admin-context env.
     *
     * @return array{courseid:int,contextid:int,userid:int}
     */
    private function setup_course(): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        global $USER;

        $course = $this->getDataGenerator()->create_course();
        return [
            'courseid' => (int)$course->id,
            'contextid' => (int)context_course::instance($course->id)->id,
            'userid' => (int)$USER->id,
        ];
    }
}
