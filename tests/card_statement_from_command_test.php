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
use ReflectionMethod;
use ReflectionProperty;
use bookingextension_agent\local\wizard\base_skill;
use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\course\skills\create_course_skill;
use bookingextension_agent\local\wizard\course\skills\scaffold_course_content_skill;
use bookingextension_agent\local\wizard\course\skills\set_course_image_skill;
use bookingextension_agent\local\wizard\dto\skill_risk_class;
use bookingextension_agent\local\wizard\interfaces\skill_interface;
use bookingextension_agent\local\wizard\services\decision\agent_decision_service;
use bookingextension_agent\local\wizard\services\proposed_action_preview;
use bookingextension_agent\local\wizard\services\security\authorization_service;
use bookingextension_agent\local\wizard\skill_registry;

/**
 * What a confirmation card says comes from the prepared command, not from the model (#2907).
 *
 * Session S9-2 of the night of 30.11.2026 (thread 13867): the user wrote "Lösch die wieder.", the card said "Ich werde
 * die Option "Pilot Undo" löschen." and the command set the option invisible. The sentence beside the buttons was the
 * model's own; the description the skill builds from the command sat in the side panel. Now that description is the
 * text of the card: title, one line per row, summary.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \bookingextension_agent\local\wizard\services\proposed_action_preview
 * @covers     \bookingextension_agent\local\wizard\services\decision\agent_decision_service
 * @covers     \bookingextension_agent\local\wizard\course\skills\create_course_skill
 * @covers     \bookingextension_agent\local\wizard\course\skills\scaffold_course_content_skill
 * @covers     \bookingextension_agent\local\wizard\course\skills\set_course_image_skill
 */
final class card_statement_from_command_test extends advanced_testcase {
    /**
     * Skip when mod_booking is not installed (generated local_wizard plugin).
     */
    protected function setUp(): void {
        \bookingextension_agent\local\wizard\testing\mod_booking_dependency::require_installed();
        parent::setUp();
    }

    /**
     * A write skill that describes its command with what the test gives it.
     *
     * @param array|null $descriptor What describe_proposed_action() returns.
     * @return base_skill
     */
    private function make_skill(?array $descriptor): base_skill {
        return new class ($descriptor) extends base_skill {
            /** @var array|null The description of the command. */
            private ?array $descriptor;

            /**
             * Build the stub.
             *
             * @param array|null $descriptor
             */
            public function __construct(?array $descriptor) {
                parent::__construct(false, skill_risk_class::R1);
                $this->descriptor = $descriptor;
            }

            /**
             * Return the skill name.
             *
             * @return string
             */
            public function get_name(): string {
                return 'mod_booking.update_thing';
            }

            /**
             * Return the skill schema.
             *
             * @return array
             */
            public function get_schema(): array {
                return ['type' => 'object', 'properties' => []];
            }

            /**
             * The description the test set.
             *
             * @param array $input
             * @return array|null
             */
            public function describe_proposed_action(array $input): ?array {
                return $this->descriptor;
            }

            /**
             * No-op execution.
             *
             * @param array $preparedinput
             * @param int $contextid
             * @param int $userid
             * @return array
             */
            public function execute(array $preparedinput, int $contextid, int $userid): array {
                return [];
            }
        };
    }

    /**
     * A registry that answers every name with the one skill.
     *
     * @param skill_interface $skill
     * @return skill_registry
     */
    private function make_registry(skill_interface $skill): skill_registry {
        return new class ($skill) extends skill_registry {
            /** @var skill_interface Skill returned for any name. */
            private skill_interface $stub;

            /**
             * Build the registry.
             *
             * @param skill_interface $stub
             */
            public function __construct(skill_interface $stub) {
                parent::__construct();
                $this->stub = $stub;
            }

            /**
             * Return the stub skill regardless of name.
             *
             * @param string $skillname
             * @return skill_interface|null
             */
            public function get_skill(string $skillname): ?skill_interface {
                return $this->stub;
            }
        };
    }

    /**
     * The description of the command that sets an option invisible.
     *
     * @return array
     */
    private function invisible_descriptor(): array {
        return [
            'title' => 'Update booking option: "Pilot Undo"',
            'summary' => '',
            'rows' => [['label' => 'Visibility', 'value' => 'invisible']],
        ];
    }

    /**
     * The message of a card after the decision service put the statement into it.
     *
     * @param skill_registry $registry
     * @param string $sentence The sentence that stood for the write.
     * @param string $message The message of the step so far.
     * @return string
     */
    private function card_message(skill_registry $registry, string $sentence, string $message): string {
        $service = new agent_decision_service($registry, new conversation_store(), new authorization_service());
        $property = new ReflectionProperty($service, 'confirmsentence');
        $property->setAccessible(true);
        $property->setValue($service, $sentence);
        $method = new ReflectionMethod($service, 'card_statement');
        $method->setAccessible(true);
        return (string)$method->invoke($service, $message, [['skill' => 'mod_booking.update_thing', 'input' => []]], 0);
    }

    /**
     * The statement is the title, one line per row and the summary of the skill's description.
     */
    public function test_statement_is_title_rows_and_summary(): void {
        $this->resetAfterTest();
        $registry = $this->make_registry($this->make_skill([
            'title' => 'Create course: Die Seidenstraße',
            'summary' => 'The texts are AI-generated when you confirm.',
            'rows' => [
                ['label' => 'Category', 'value' => 'Marketing'],
                ['label' => 'Summary', 'value' => "First line\nsecond line"],
                ['label' => '', 'value' => 'a value without a label'],
            ],
        ]));

        $statement = proposed_action_preview::build_statement([['skill' => 'course.create_course', 'input' => []]], $registry);

        $this->assertSame(
            "Create course: Die Seidenstraße\n- Category: Marketing\n- Summary: First line second line\n"
                . "- a value without a label\nThe texts are AI-generated when you confirm.",
            $statement
        );
    }

    /**
     * Without a description there is no statement, and the preview stays what it was.
     */
    public function test_no_description_gives_no_statement(): void {
        $this->resetAfterTest();
        $registry = $this->make_registry($this->make_skill(null));
        $commands = [['skill' => 'mod_booking.update_thing', 'input' => []]];

        $this->assertSame('', proposed_action_preview::build_statement($commands, $registry));
        $this->assertSame('', proposed_action_preview::build_preview_json($commands, $registry));
    }

    /**
     * Several commands are numbered in the statement as they are in the preview, which holds the same descriptions.
     */
    public function test_several_commands_are_numbered_like_the_preview(): void {
        $this->resetAfterTest();
        $registry = $this->make_registry($this->make_skill($this->invisible_descriptor()));
        $commands = [
            ['skill' => 'mod_booking.update_thing', 'input' => []],
            ['skill' => 'mod_booking.update_thing', 'input' => []],
        ];

        $statement = proposed_action_preview::build_statement($commands, $registry);
        $preview = json_decode(proposed_action_preview::build_preview_json($commands, $registry), true);

        $this->assertStringContainsString('(1/2) Update booking option: "Pilot Undo"', $statement);
        $this->assertStringContainsString('(2/2) Update booking option: "Pilot Undo"', $statement);
        $this->assertSame(2, substr_count($statement, '- Visibility: invisible'));
        $actions = (array)$preview['payload']['actions'];
        $this->assertCount(2, $actions);
        foreach ($actions as $action) {
            $this->assertStringContainsString((string)$action['title'], $statement);
        }
        $this->assertStringContainsString((string)$actions[0]['summary'], $statement);
    }

    /**
     * That more steps of a plan follow is said from the count the engine has, not by a sentence of the model.
     */
    public function test_steps_that_follow_are_named(): void {
        $this->resetAfterTest();
        $registry = $this->make_registry($this->make_skill($this->invisible_descriptor()));
        $commands = [['skill' => 'mod_booking.update_thing', 'input' => []]];

        $alone = proposed_action_preview::build_statement($commands, $registry);
        $firstoffive = proposed_action_preview::build_statement($commands, $registry, 4);

        $note = get_string('ai_preview_series_remaining', 'bookingextension_agent', 4);
        $this->assertStringNotContainsString($note, $alone);
        $this->assertSame($alone . "\n" . $note, $firstoffive);
    }

    /**
     * The sentence of the model is replaced: the card says what the command does, not what the sentence promised.
     */
    public function test_the_card_says_what_the_command_does(): void {
        $this->resetAfterTest();
        $registry = $this->make_registry($this->make_skill($this->invisible_descriptor()));
        $sentence = 'Ich werde die Option "Pilot Undo" löschen.';

        $message = $this->card_message($registry, $sentence, $sentence);

        $this->assertSame("Update booking option: \"Pilot Undo\"\n- Visibility: invisible", $message);
        $this->assertStringNotContainsString('löschen', $message);
    }

    /**
     * What a read-only command of the same step reported before the write stays in front of the statement.
     */
    public function test_a_report_before_the_write_stays(): void {
        $this->resetAfterTest();
        $registry = $this->make_registry($this->make_skill($this->invisible_descriptor()));
        $sentence = 'Ich werde die Option "Pilot Undo" löschen.';
        $report = 'Die Option "Pilot Undo" hat 3 Buchungen.';

        $message = $this->card_message($registry, $sentence, $report . "\n\n" . $sentence);

        $this->assertSame($report . "\n\nUpdate booking option: \"Pilot Undo\"\n- Visibility: invisible", $message);
    }

    /**
     * A command that no skill describes keeps the sentence it has.
     */
    public function test_without_a_description_the_sentence_stays(): void {
        $this->resetAfterTest();
        $registry = $this->make_registry($this->make_skill(null));
        $sentence = 'Ich werde die Option "Pilot Undo" löschen.';

        $this->assertSame($sentence, $this->card_message($registry, $sentence, $sentence));
    }

    /**
     * The three descriptions that held fixed English text take every word from the language files.
     */
    public function test_the_course_descriptions_come_from_lang_strings(): void {
        $this->resetAfterTest();
        $component = 'bookingextension_agent';

        $course = (new create_course_skill())->describe_proposed_action([
            'fullname' => 'Die Seidenstraße', 'shortname' => 'SEIDE', 'categoryname' => 'Marketing', 'visible' => 1,
        ]);
        $this->assertSame(get_string('previewtitle_createcourse', $component, 'Die Seidenstraße'), $course['title']);
        $this->assertSame([
            ['label' => get_string('previewlabel_coursename', $component), 'value' => 'Die Seidenstraße'],
            ['label' => get_string('previewlabel_shortname', $component), 'value' => 'SEIDE'],
            ['label' => get_string('previewlabel_category', $component), 'value' => 'Marketing'],
            [
                'label' => get_string('previewlabel_visibility', $component),
                'value' => get_string('previewvalue_visible', $component),
            ],
        ], $course['rows']);

        $scaffold = (new scaffold_course_content_skill())->describe_proposed_action([
            'coursefullname' => 'Die Seidenstraße', 'topic' => 'Handel', 'chapters' => 3, 'practicequizzes' => false,
            'finalquiz' => true,
        ]);
        $this->assertSame(get_string('previewtitle_scaffoldcourse', $component, 'Die Seidenstraße'), $scaffold['title']);
        $this->assertSame(get_string('previewsummary_scaffoldcourse', $component), $scaffold['summary']);
        $rows = array_column($scaffold['rows'], 'value', 'label');
        $this->assertSame('Handel', $rows[get_string('previewlabel_topic', $component)]);
        $this->assertSame(
            get_string('previewvalue_scaffoldstructure', $component, 3),
            $rows[get_string('previewlabel_structure', $component)]
        );
        $this->assertSame(get_string('no'), $rows[get_string('previewlabel_practicequizzes', $component)]);
        $this->assertSame(get_string('previewvalue_graded', $component), $rows[get_string('previewlabel_finalquiz', $component)]);

        // The number of questions the command carries stands on the card (threads 19174 and 19175, 16.12.2026: the
        // card said "Final quiz: yes (graded)", the user read the five questions as lost and discarded it 13 times).
        $five = (new scaffold_course_content_skill())->describe_proposed_action([
            'coursefullname' => 'Das antike Rom', 'topic' => 'Rom', 'chapters' => 3, 'practicequizzes' => true,
            'finalquiz' => true, 'quizquestions' => 5,
        ]);
        $rows = array_column($five['rows'], 'value', 'label');
        $this->assertSame(
            get_string('previewvalue_gradedquestions', $component, 5),
            $rows[get_string('previewlabel_finalquiz', $component)]
        );
        $this->assertSame(
            get_string('previewvalue_perchapterquestions', $component, 5),
            $rows[get_string('previewlabel_practicequizzes', $component)]
        );
        $this->assertStringContainsString('5', $rows[get_string('previewlabel_finalquiz', $component)]);
        $one = (new scaffold_course_content_skill())->describe_proposed_action([
            'coursefullname' => 'Das antike Rom', 'topic' => 'Rom', 'chapters' => 3, 'practicequizzes' => false,
            'finalquiz' => true, 'quizquestions' => 1,
        ]);
        $rows = array_column($one['rows'], 'value', 'label');
        $this->assertSame(
            get_string('previewvalue_gradedquestion', $component),
            $rows[get_string('previewlabel_finalquiz', $component)]
        );
        $this->assertSame(get_string('no'), $rows[get_string('previewlabel_practicequizzes', $component)]);

        $image = (new set_course_image_skill())->describe_proposed_action([
            'coursefullname' => 'Die Seidenstraße', 'imagetitle' => 'Karawane', 'imageshows' => 'Kamele in der Wüste',
            'imagecredit' => 'A. Photographer, CC BY 4.0', 'replacesimage' => true,
        ]);
        $this->assertSame(get_string('previewtitle_setcourseimage', $component, 'Die Seidenstraße'), $image['title']);
        $this->assertSame(get_string('previewsummary_setcourseimage', $component), $image['summary']);
        $rows = array_column($image['rows'], 'value', 'label');
        $this->assertSame('Karawane', $rows[get_string('previewlabel_image', $component)]);
        $this->assertSame(
            get_string('previewvalue_isreplaced', $component),
            $rows[get_string('previewlabel_currentimage', $component)]
        );
    }

    /**
     * Every string of these descriptions exists in German and in English.
     */
    public function test_the_strings_exist_in_both_languages(): void {
        $keys = [
            'previewlabel_coursename', 'previewlabel_coursesummary', 'previewlabel_currentimage', 'previewlabel_finalquiz',
            'previewlabel_image', 'previewlabel_imagecredit', 'previewlabel_imageshows', 'previewlabel_practicequizzes',
            'previewlabel_shortname', 'previewlabel_structure', 'previewlabel_topic', 'previewsummary_scaffoldcourse',
            'previewsummary_setcourseimage', 'previewtitle_createcourse', 'previewtitle_scaffoldcourse',
            'previewtitle_setcourseimage', 'previewvalue_graded', 'previewvalue_gradedquestion',
            'previewvalue_gradedquestions', 'previewvalue_isreplaced', 'previewvalue_perchapter',
            'previewvalue_perchapterquestion', 'previewvalue_perchapterquestions', 'previewvalue_scaffoldstructure',
        ];
        $root = dirname(__DIR__) . '/lang/';
        // Read from the files: the test site has no German language pack, the string manager would answer in English.
        $texts = [];
        foreach (['en', 'de'] as $lang) {
            $string = [];
            include($root . $lang . '/bookingextension_agent.php');
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $string, $lang);
                $this->assertNotSame('', trim((string)$string[$key]), $lang . ' ' . $key);
            }
            $texts[$lang] = array_intersect_key($string, array_flip($keys));
        }
        foreach ($keys as $key) {
            $this->assertNotSame($texts['en'][$key], $texts['de'][$key], $key);
        }
    }
}
