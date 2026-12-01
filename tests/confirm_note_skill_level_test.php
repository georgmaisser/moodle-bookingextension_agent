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
use context_course;
use context_module;
use ReflectionMethod;
use bookingextension_agent\local\wizard\skill_registry;
use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\services\security\authorization_service;
use bookingextension_agent\local\wizard\services\decision\agent_decision_service;

/**
 * The note under a confirmation card names the place the skill is carried out at, not the page the chat is open on.
 *
 * Praxissuite row K2-d (none in 3 of 3 conversations in every full run; exploration e1: the right card discarded 19 and
 * 21 times): the user asked for a new course while a course page was open. The card said it would create the course and
 * its note said "wird ausgeführt in: Kurs Winter School 2026". create_course declares the site as its level and the
 * executor runs it there; the note took the context of the chat. The same was repaired for a chat on the dashboard
 * (thread 591), not for a chat on a course page.
 *
 * @package    bookingextension_agent
 * @covers     \bookingextension_agent\local\wizard\services\decision\agent_decision_service
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class confirm_note_skill_level_test extends advanced_testcase {
    /**
     * The note for commands, built by a decision service with real dependencies.
     *
     * @param array $commands
     * @param int $ambientcontextid
     * @return string
     */
    private function note(array $commands, int $ambientcontextid): string {
        $service = new agent_decision_service(
            skill_registry::make_default(),
            new conversation_store(),
            new authorization_service()
        );
        $method = new ReflectionMethod($service, 'build_operating_context_note');
        $method->setAccessible(true);
        return (string)$method->invoke($service, $commands, $ambientcontextid, '');
    }

    /**
     * A new course is created at the level of the site, whichever course page the chat is open on.
     */
    public function test_a_site_level_skill_started_on_a_course_page_names_the_site(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Winter School 2026']);
        $coursectxid = (int)context_course::instance($course->id)->id;
        $site = get_string('agent_confirm_target_site', 'bookingextension_agent');

        // As the preflight hands the command on: with the context of the chat as its operating context.
        $carried = $this->note([['skill' => 'course.create_course', 'operating_contextid' => $coursectxid]], $coursectxid);
        $this->assertStringContainsString($site, $carried);
        $this->assertStringNotContainsString('Winter School 2026', $carried);

        // And with no operating context on the command, where the note falls back to the context of the chat.
        $ambient = $this->note([['skill' => 'course.create_course']], $coursectxid);
        $this->assertStringContainsString($site, $ambient);
        $this->assertStringNotContainsString('Winter School 2026', $ambient);
    }

    /**
     * A skill that works on the course names the course when the chat is open inside one of its activities.
     */
    public function test_a_course_level_skill_started_in_an_activity_names_the_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Level Host Course']);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Open Page Q21']);
        $modulectxid = (int)context_module::instance($page->cmid)->id;

        $note = $this->note([['skill' => 'course.add_activity']], $modulectxid);

        $this->assertStringContainsString('Level Host Course', $note);
        $this->assertStringContainsString('ID ' . $course->id, $note);
        $this->assertStringNotContainsString('Open Page Q21', $note);
    }

    /**
     * A skill whose command already is at its level keeps the place: the activity for a module skill, the course for
     * a course skill.
     */
    public function test_a_command_at_the_level_of_its_skill_keeps_its_place(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Level Host Course']);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Open Page Q21']);
        $modulectxid = (int)context_module::instance($page->cmid)->id;
        $coursectxid = (int)context_course::instance($course->id)->id;

        $module = $this->note([['skill' => 'mod_booking.update_option', 'operating_contextid' => $modulectxid]], 999999);
        $this->assertStringContainsString('Open Page Q21', $module);

        $courselevel = $this->note([['skill' => 'course.add_activity', 'operating_contextid' => $coursectxid]], 999999);
        $this->assertStringContainsString('Level Host Course', $courselevel);

        // A module skill on a course page stays where the chat is: the engine names no activity it does not know.
        $broader = $this->note([['skill' => 'mod_booking.update_option']], $coursectxid);
        $this->assertStringContainsString('Level Host Course', $broader);
    }
}
