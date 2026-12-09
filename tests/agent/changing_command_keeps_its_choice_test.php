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
 * The answer to a skill's question with a choice continues the command, also when the command changes something.
 *
 * @package    bookingextension_agent
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace bookingextension_agent;

use bookingextension_agent\local\wizard\agent_runtime;
use bookingextension_agent\local\wizard\base_skill;
use bookingextension_agent\local\wizard\conversation_store;
use bookingextension_agent\local\wizard\dto\skill_risk_class;
use bookingextension_agent\local\wizard\interfaces\issue_code_provider_interface;
use bookingextension_agent\local\wizard\interfaces\skill_provider_interface;
use bookingextension_agent\local\wizard\interpreter;
use bookingextension_agent\local\wizard\orchestrator;
use bookingextension_agent\local\wizard\services\clarification_answer_service;
use bookingextension_agent\local\wizard\services\security\authorization_service;
use bookingextension_agent\local\wizard\skill_registry;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/abstract_agent_testcase.php');
require_once(__DIR__ . '/scripted_llm_trait.php');

/**
 * Praxissuite T5-a, run t68, thread 17641 (2026-12-09): the constructor built the whole rule (unit "vertrieb", due
 * 31.3., the training, the reminder); the skill asked which of three units is meant; the command was dropped. On
 * the answer "Vertrieb (Messe)" the planner built the command again, had the whole conversation in its prompt and
 * asked for the date. Since 07.12. the engine keeps a read-only command for such an answer; a command that
 * changes something is kept now as well and comes back as its card.
 *
 * The probe skill stands for create_rule: it changes something, it asks with `candidates` (so the turn goes
 * through the one re-plan round first, as in thread 17641) and with `user_choice`.
 *
 * @group bookingextension_agent
 * @group bookingextension_agent_agent
 * @covers \bookingextension_agent\local\wizard\services\clarification_answer_service
 * @covers \bookingextension_agent\local\wizard\services\decision\agent_decision_service
 * @covers \bookingextension_agent\local\wizard\agent_runtime
 * @covers \bookingextension_agent\local\wizard\orchestrator
 */
final class changing_command_keeps_its_choice_test extends abstract_agent_testcase {
    use scripted_llm_trait;

    /**
     * The probe skill. It carries the name of a real skill of mod_booking that changes something, so that the
     * governance gate finds the capability of that name; nothing else of that skill is used.
     */
    private const SKILL = 'mod_booking.add_price_category';

    /** What the first message gave, apart from the unit. */
    private const GIVEN = ['name' => 'Zeitmanagement', 'unitquery' => 'vertrieb', 'fixeddate' => '31.3.'];

    protected function setUp(): void {
        parent::setUp();
        $this->enforcegeneratetextassertion = false;
        $this->register_live_wunderbyte_provider(
            'test-dummy-key-not-used',
            'test-model',
            'test-model',
            'test-embedding',
            'https://llm.wunderbyte.at/v1/chat/completions',
            'https://llm.wunderbyte.at/v1/embeddings'
        );
    }

    protected function tearDown(): void {
        $this->clear_scripted_planner();
        parent::tearDown();
    }

    /**
     * A skill that changes something and asks which unit is meant, as local_taskflow.create_rule does.
     *
     * @return base_skill
     */
    private function make_probe_skill(): base_skill {
        return new class extends base_skill {
            /**
             * It changes something.
             */
            public function __construct() {
                parent::__construct(false, skill_risk_class::R1);
            }

            /**
             * Name.
             *
             * @return string
             */
            public function get_name(): string {
                return 'mod_booking.add_price_category';
            }

            /**
             * Schema.
             *
             * @return array
             */
            public function get_schema(): array {
                return [
                    'version' => 1,
                    'description' => 'Probe: creates a rule for a unit.',
                    'readonly' => false,
                    'input' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string', 'description' => 'Name of the rule.'],
                            'unitquery' => ['type' => 'string', 'description' => 'Name of the unit.'],
                            'unitid' => ['type' => 'integer', 'description' => 'Id of the unit.'],
                            'fixeddate' => ['type' => 'string', 'description' => 'Due date.'],
                            'messagequeries' => ['type' => 'array', 'description' => 'Names of message templates.'],
                        ],
                        'required' => [],
                    ],
                ];
            }

            /**
             * The unit resolves by id; a name that three units carry asks, with the list as a choice.
             *
             * @param array $input
             * @param int $contextid
             * @param int $userid
             * @return array
             */
            protected function run_preflight(array $input, int $contextid, int $userid): array {
                $issues = [];
                if ((int)($input['unitid'] ?? 0) <= 0) {
                    $units = [13 => 'Firma/Vertrieb/Aussendienst', 12 => 'Firma/Vertrieb/Innendienst', 10 => 'Firma/Vertrieb'];
                    $candidates = [];
                    $options = [];
                    foreach ($units as $id => $path) {
                        $candidates[] = ['id' => $id, 'name' => $path];
                        $own = substr($path, (int)strrpos($path, '/') + 1);
                        $options[] = ['value' => $id, 'label' => $path, 'also' => [$own, '#' . $id]];
                    }
                    $issues[] = [
                        'code' => 'PROBE_UNIT_AMBIGUOUS',
                        'severity' => 'needs_clarification',
                        'field' => 'unitquery',
                        'message' => 'Several units match. Which one is meant?',
                        'candidates' => $candidates,
                        'user_choice' => ['field' => 'unitid', 'options' => $options],
                    ];
                }
                // The words for the reminder name no template: the templates that exist are offered (no choice
                // for the user, the planner may take one from the user's words).
                if (isset($input['messagequeries']) && $input['messagequeries'] !== ['Erinnerung 7 Tage']) {
                    $issues[] = [
                        'code' => 'PROBE_MESSAGE_NOT_FOUND',
                        'severity' => 'needs_clarification',
                        'field' => 'messagequeries',
                        'message' => 'No message template matches.',
                        'candidates' => [['id' => 1, 'name' => 'Erinnerung 7 Tage']],
                    ];
                }
                return empty($issues) ? $this->pass($input) : $this->invalid($issues);
            }

            /**
             * Nothing to do: the tests end at the card.
             *
             * @param array $input
             * @param int $contextid
             * @param int $userid
             * @return array
             */
            public function execute(array $input, int $contextid, int $userid): array {
                return ['status' => 'ok', 'detail' => 'probe ran', 'observation_full' => 'probe ran'];
            }
        };
    }

    /**
     * A conversation whose registry knows the probe skill.
     *
     * @return array{0: conversation_store, 1: agent_runtime, 2: int, 3: int} Store, runtime, thread id, context id.
     */
    private function conversation(): array {
        global $USER;
        // Admin, as in readonly_preflight_runs_before_execution_test: governance is not what is measured here.
        $this->setAdminUser();
        $_POST['sesskey'] = sesskey();
        $registry = $this->registry_with_probe();
        $store = new conversation_store();
        $runtime = new agent_runtime(
            $registry,
            new orchestrator($registry, new interpreter($registry), $store),
            $store,
            new authorization_service()
        );
        $contextid = $this->booking_contextid();
        $threadid = (int)$store->create_fresh_thread((int)$USER->id, $contextid)->id;
        $this->trackedllmthreadids[] = $threadid;
        return [$store, $runtime, $threadid, $contextid];
    }

    /**
     * Registry that knows the probe skill.
     *
     * @return skill_registry
     */
    private function registry_with_probe(): skill_registry {
        // Only the probe: the skill of the same name must not be there first.
        $registry = new skill_registry();
        $skill = $this->make_probe_skill();
        $registry->register(new class ($skill) implements skill_provider_interface {
            /** @var base_skill */
            private base_skill $skill;

            /**
             * Carry the skill.
             *
             * @param base_skill $skill
             */
            public function __construct(base_skill $skill) {
                $this->skill = $skill;
            }

            /**
             * Component.
             *
             * @return string
             */
            public function get_component(): string {
                return 'mod/booking';
            }

            /**
             * Skills.
             *
             * @return array
             */
            public function get_skills(): array {
                return [$this->skill];
            }

            /**
             * No packs.
             *
             * @return array
             */
            public function get_contextual_prompt_packs(): array {
                return [];
            }

            /**
             * No issue codes.
             *
             * @return issue_code_provider_interface|null
             */
            public function get_issue_code_provider(): ?issue_code_provider_interface {
                return null;
            }

            /**
             * No guidance.
             *
             * @return array
             */
            public function get_prompt_guidance(): array {
                return [];
            }
        });
        $this->assertNotNull(
            $registry->get_skill(self::SKILL),
            'the probe skill is registered: ' . implode(' | ', (array)$registry->get_contract_diagnostics())
        );
        return $registry;
    }

    /**
     * One user turn.
     *
     * @param string $message
     * @param array $conversation
     * @return array The runtime's result.
     */
    private function say(string $message, array $conversation): array {
        global $USER;
        [$store, $runtime, $threadid, $contextid] = $conversation;
        $store->add_message($threadid, 'user', $message);
        return $runtime->run_loop($threadid, $contextid, (int)$USER->id);
    }

    /**
     * The first turn as in thread 17641: the command is built whole, the skill asks, the re-plan round ends as the
     * planner's wording of the same question.
     *
     * @param array $conversation
     * @param array $laterselector Selector answers for the turns after the first.
     * @param array $laterconstructor Constructor answers for the turns after the first.
     * @return array The result of the first turn.
     */
    private function ask_for_the_rule(array $conversation, array $laterselector = [], array $laterconstructor = []): array {
        // The selector planned a step of its own for the reminder in every conversation of the row, in both rounds.
        $selected = $this->selector_skill_call(self::SKILL, ['create a reminder rule'], 'create_rule');
        $this->install_phase_scripted_planner(
            array_merge([$selected, $selected], $laterselector),
            array_merge([
                $this->constructor_confirmation_request(self::SKILL, self::GIVEN),
                $this->constructor_clarification('Welche Einheit ist gemeint: Aussendienst, Innendienst oder Vertrieb?'),
            ], $laterconstructor)
        );
        $result = $this->say('alle im vertrieb müssen bis 31.3. die schulung zeitmanagement machen', $conversation);
        $this->assertSame('clarification', (string)($result['response_type'] ?? ''), json_encode([
            'codes' => $result['issue_codes'] ?? [],
            'errors' => $result['errors'] ?? [],
            'message' => $result['message'] ?? '',
            'phases' => $this->scripted_phase_sequence(),
        ]));
        return $result;
    }

    /**
     * The decision service hands the choice of the skill's question on, with the command as it entered preflight.
     */
    public function test_the_decision_hands_the_choice_on(): void {
        global $USER;
        [$store, , $threadid, $contextid] = $this->conversation();
        $service = new \bookingextension_agent\local\wizard\services\decision\agent_decision_service(
            $this->registry_with_probe(),
            $store,
            new authorization_service()
        );

        $decision = $service->process([
            'response_type' => 'confirmation_request',
            'message' => '',
            'commands' => [['skill' => self::SKILL, 'version' => 1, 'input' => self::GIVEN, '_structural_validated' => true]],
        ], $threadid, $contextid, (int)$USER->id, 'de');

        $this->assertSame('clarification', (string)($decision['response_type'] ?? ''), json_encode($decision));
        $choice = $decision[clarification_answer_service::RESULT_KEY] ?? null;
        $this->assertIsArray($choice, json_encode($decision));
        $this->assertSame('unitid', (string)$choice['field']);
        $this->assertSame(self::GIVEN, (array)($choice['command']['input'] ?? []));
    }

    /**
     * The question keeps the command it was about, with the choice, through the re-plan round of the turn.
     */
    public function test_the_question_keeps_the_changing_command(): void {
        $conversation = $this->conversation();
        [$store, , $threadid] = $conversation;

        $this->ask_for_the_rule($conversation);
        $this->assertSame('SCSC', $this->scripted_phase_sequence(), 'the question was followed by one re-plan round');

        $kept = (string)$store->get_thread_metadata_value($threadid, clarification_answer_service::METADATA_KEY);
        $record = json_decode($kept, true);
        $this->assertIsArray($record, 'a command is kept');
        $this->assertTrue((bool)($record['labels_only'] ?? false), 'the question shown is the planner\'s wording');
        $this->assertSame(self::SKILL, (string)($record['skill'] ?? ''));
        $this->assertSame(self::GIVEN, (array)($record['input'] ?? []), 'the command as the constructor built it');
        $this->assertSame('unitid', (string)($record['field'] ?? ''));
        $this->assertCount(3, (array)($record['options'] ?? []));
        $this->assertSame(['Vertrieb', '#10'], (array)($record['options'][2]['also'] ?? []));
    }

    /**
     * The ways the user can name the unit: its own name, the path the question shows, the number.
     *
     * @return array[]
     */
    public static function answer_provider(): array {
        return [
            'the own name, as the person of the suite answered' => ['Vertrieb'],
            'the path' => ['Firma/Vertrieb'],
            'the number as the question shows it' => ['#10'],
            'with quotes and a full stop' => ['"vertrieb".'],
        ];
    }

    /**
     * The answer goes into the kept command; it comes back as its card with everything the first message gave, and
     * no planner call builds it a second time.
     *
     * @dataProvider answer_provider
     * @param string $answer
     */
    public function test_the_answer_continues_the_command_as_its_card(string $answer): void {
        $conversation = $this->conversation();
        [$store, , $threadid] = $conversation;
        // What the model did in thread 17641: asked for the date the first message had given.
        $this->ask_for_the_rule(
            $conversation,
            [$this->selector_skill_call(self::SKILL)],
            [$this->constructor_clarification('Bis zu welchem Datum muss die Schulung abgeschlossen sein?')]
        );
        $callsbefore = count($this->scriptedplannerprompts);

        $result = $this->say($answer, $conversation);

        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode($result));
        $input = (array)($result['commands'][0]['input'] ?? []);
        $this->assertSame(self::SKILL, (string)($result['commands'][0]['skill'] ?? ''));
        $this->assertSame(10, (int)($input['unitid'] ?? 0), 'the answer is the unit');
        $this->assertSame('31.3.', (string)($input['fixeddate'] ?? ''), 'the date of the first message is kept');
        $this->assertSame('Zeitmanagement', (string)($input['name'] ?? ''));
        $this->assertCount($callsbefore, $this->scriptedplannerprompts, 'no planner call built the command again');
        $kept = (string)$store->get_thread_metadata_value($threadid, clarification_answer_service::METADATA_KEY);
        $this->assertSame('', trim($kept), 'the record is used up');
    }

    /**
     * The conversation of thread 17651 to its end: after the unit is settled the skill offers the message templates,
     * the planner builds the command again for that and writes another unit. The round is about the template: the
     * unit the user named, the date and the name stay.
     */
    public function test_a_second_question_with_choices_changes_only_its_field(): void {
        $conversation = $this->conversation();
        $given = self::GIVEN + ['messagequeries' => ['erinnerung eine woche vorher']];
        $selected = $this->selector_skill_call(self::SKILL, ['create a reminder rule'], 'create_rule');
        $this->install_phase_scripted_planner(
            [$selected, $selected, $selected],
            [
                $this->constructor_confirmation_request(self::SKILL, $given),
                $this->constructor_clarification('Welche Einheit ist gemeint: Aussendienst, Innendienst oder Vertrieb?'),
                // The rebuilt command of the round for the template, with the slip of thread 17651 and without the date.
                $this->constructor_confirmation_request(self::SKILL, [
                    'name' => 'Zeitmanagement',
                    'unitid' => 13,
                    'messagequeries' => ['Erinnerung 7 Tage'],
                ]),
            ]
        );
        $first = $this->say('alle im vertrieb müssen bis 31.3. die schulung zeitmanagement machen, mit erinnerung', $conversation);
        $this->assertSame('clarification', (string)($first['response_type'] ?? ''), json_encode($first['issue_codes'] ?? []));

        $result = $this->say('Vertrieb', $conversation);

        $this->assertSame('confirmation_request', (string)($result['response_type'] ?? ''), json_encode([
            'codes' => $result['issue_codes'] ?? [],
            'phases' => $this->scripted_phase_sequence(),
        ]));
        $input = (array)($result['commands'][0]['input'] ?? []);
        $this->assertSame(10, (int)($input['unitid'] ?? 0), 'the unit the user named, not the one of the rebuilt command');
        $this->assertSame(['Erinnerung 7 Tage'], (array)($input['messagequeries'] ?? []), 'the template the round was about');
        $this->assertSame('31.3.', (string)($input['fixeddate'] ?? ''), 'the date the rebuilt command left out');
        $this->assertSame('Zeitmanagement', (string)($input['name'] ?? ''));
    }

    /**
     * Another answer is left to the planner, as before, and a text two units share chooses nothing.
     */
    public function test_another_answer_is_left_to_the_planner(): void {
        $conversation = $this->conversation();
        $this->ask_for_the_rule(
            $conversation,
            [$this->selector_skill_call(self::SKILL)],
            [$this->constructor_clarification('Welche Einheit genau?')]
        );
        $callsbefore = count($this->scriptedplannerprompts);

        $result = $this->say('die vom Innendienst oder so', $conversation);

        $this->assertSame('clarification', (string)($result['response_type'] ?? ''));
        $this->assertGreaterThan($callsbefore, count($this->scriptedplannerprompts), 'the planner read the answer');
    }

    /**
     * A bare number does not pick a unit here: the question the user saw is the planner's wording after the
     * re-plan round and may have asked for something else ("how many places?").
     */
    public function test_a_bare_number_is_left_to_the_planner_after_a_replan_round(): void {
        $conversation = $this->conversation();
        $this->ask_for_the_rule(
            $conversation,
            [$this->selector_skill_call(self::SKILL)],
            [$this->constructor_clarification('Welche Einheit genau?')]
        );
        $callsbefore = count($this->scriptedplannerprompts);

        $result = $this->say('10', $conversation);

        $this->assertSame('clarification', (string)($result['response_type'] ?? ''));
        $this->assertGreaterThan($callsbefore, count($this->scriptedplannerprompts), 'the planner read the answer');
    }

    /**
     * The further texts of an option: matched like its label, and a text two options share chooses nothing.
     */
    public function test_further_texts_of_an_option(): void {
        $conversation = $this->conversation();
        [$store, , $threadid] = $conversation;
        $service = new clarification_answer_service($store);
        $keep = function (array $options) use ($service, $threadid): void {
            $service->remember($threadid, ['user_choice' => [
                'field' => 'unitid',
                'options' => $options,
                'command' => ['skill' => self::SKILL, 'version' => 1, 'input' => ['name' => 'X']],
            ]], true);
        };

        $keep([
            ['value' => 10, 'label' => 'Firma/Vertrieb', 'also' => ['Vertrieb', 'Firma/Vertrieb']],
            ['value' => 12, 'label' => 'Firma/Vertrieb/Innendienst', 'also' => ['Innendienst']],
        ]);
        $command = $service->command_for_answer($threadid, 'innendienst');
        $this->assertSame(12, (int)($command['input']['unitid'] ?? 0));
        $this->assertSame('X', (string)($command['input']['name'] ?? ''));

        $keep([
            ['value' => 10, 'label' => 'Nord/Vertrieb', 'also' => ['Vertrieb']],
            ['value' => 20, 'label' => 'Süd/Vertrieb', 'also' => ['Vertrieb']],
        ]);
        $this->assertNull($service->command_for_answer($threadid, 'Vertrieb'), 'two units carry that name');
        // The question that listed the options is the one the user saw: the value it showed counts too.
        $this->assertSame(20, (int)($service->command_for_answer($threadid, '20')['input']['unitid'] ?? 0));
    }
}
