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

use bookingextension_agent\local\wizard\services\trial\trial_provisioner;
use bookingextension_agent\local\wizard\wb_action_names;

/**
 * A site set up from a trial or a purchased key gets the content and the image action of the Wunderbyte provider.
 *
 * The provisioner writes the action configuration of the provider instance, and on an existing instance it replaces
 * the whole configuration. Its list had the five actions of June 2026; generate_content (provider 2026101900) and
 * inspect_image (2026111800) were never added. So a site that entered a purchased key had no entry for them, the
 * agent fell back to generate_text without a word, and the content model could not be switched on there.
 *
 * @package    bookingextension_agent
 * @category   test
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \bookingextension_agent\local\wizard\services\trial\trial_provisioner
 */
final class trial_optional_provider_actions_test extends \advanced_testcase {
    /** @var string The chat endpoint the provisioner derives from the gateway URL. */
    private const CHAT = 'https://llm.wunderbyte.at/v1/chat/completions';

    /**
     * The configuration the provisioner writes for a trial or a purchased key.
     *
     * @param trial_provisioner|null $provisioner
     * @param string $strategy
     * @return array
     */
    private function trial_config(?trial_provisioner $provisioner = null, string $strategy = 'wunderbyte'): array {
        $build = new \ReflectionMethod(trial_provisioner::class, 'build_actionconfig');
        return $build->invoke($provisioner ?? new trial_provisioner(), $strategy, 'https://llm.wunderbyte.at');
    }

    /**
     * The configuration the provisioner writes when it takes over an existing access.
     *
     * @param string $chatendpoint
     * @param string $chatmodel
     * @return array
     */
    private function cloned_config(string $chatendpoint, string $chatmodel): array {
        $build = new \ReflectionMethod(trial_provisioner::class, 'build_cloned_actionconfig');
        return $build->invoke(new trial_provisioner(), $chatendpoint, $chatmodel);
    }

    /**
     * A provisioner on a site whose provider has only the given optional actions.
     *
     * @param string[] $available Action class names the provider has.
     * @return trial_provisioner
     */
    private function provisioner_with_provider_actions(array $available): trial_provisioner {
        return new class ($available) extends trial_provisioner {
            /**
             * Constructor.
             *
             * @param string[] $available Action class names the provider has.
             */
            public function __construct(
                /** @var string[] Action class names the provider has. */
                private array $available
            ) {
            }

            /**
             * Whether the provider of this test site has an action.
             *
             * @param string $actionclass Action class name.
             * @return bool
             */
            protected function provider_has_action(string $actionclass): bool {
                return in_array($actionclass, $this->available, true);
            }
        };
    }

    /**
     * Skip where the installed provider is older than the two actions.
     */
    private function require_both_actions(): void {
        if (!class_exists(wb_action_names::GENERATE_CONTENT) || !class_exists(wb_action_names::INSPECT_IMAGE)) {
            $this->markTestSkipped('aiprovider_wunderbyte without generate_content or inspect_image');
        }
    }

    /**
     * Trial and purchased key: both actions are configured, on the gateway, without an instruction.
     */
    public function test_a_trial_site_gets_the_content_and_the_image_action(): void {
        $this->require_both_actions();
        $config = $this->trial_config();

        $content = $config[wb_action_names::GENERATE_CONTENT] ?? null;
        $this->assertNotNull($content, 'generate_content is not configured');
        $this->assertTrue($content['enabled']);
        $this->assertSame(self::CHAT, $content['settings']['endpoint']);
        $this->assertSame('wunderbyte-privat-content', $content['settings']['model']);
        $this->assertSame('', $content['settings']['systeminstruction']);
        // As generate_text, which writes the content while the content model is off or fails.
        $this->assertSame(0.3, $content['settings']['temperature']);
        $this->assertSame(
            $config[\core_ai\aiactions\generate_text::class]['settings']['temperature'],
            $content['settings']['temperature'],
        );

        $image = $config[wb_action_names::INSPECT_IMAGE] ?? null;
        $this->assertNotNull($image, 'inspect_image is not configured');
        $this->assertTrue($image['enabled']);
        $this->assertSame(self::CHAT, $image['settings']['endpoint']);
        $this->assertSame('wunderbyte-privat', $image['settings']['model']);
        $this->assertSame('', $image['settings']['systeminstruction']);
        $this->assertSame(0.0, $image['settings']['temperature']);
    }

    /**
     * The five actions the provisioner wrote before keep their models and temperatures.
     */
    public function test_the_other_actions_stay_as_they_were(): void {
        $config = $this->trial_config();

        $expected = [
            wb_action_names::GENERATE_EMBEDDINGS => ['wunderbyte-embeddings', null],
            wb_action_names::PLANNER_DECIDE => ['wunderbyte-privat-mini', 0.0],
            wb_action_names::PLANNER_CONSTRUCT => ['wunderbyte-privat', 0.0],
            wb_action_names::GENERATE_AGENT_REPLY => ['wunderbyte-privat', 0.3],
            \core_ai\aiactions\generate_text::class => ['wunderbyte-privat', 0.3],
        ];
        foreach ($expected as $action => [$model, $temperature]) {
            $this->assertArrayHasKey($action, $config, $action);
            $this->assertTrue($config[$action]['enabled'], $action);
            $this->assertSame($model, $config[$action]['settings']['model'], $action);
            $this->assertSame($temperature, $config[$action]['settings']['temperature'] ?? null, $action);
        }
    }

    /**
     * Taking over an existing access: on the Wunderbyte gateway the content alias and the chat alias, on another
     * endpoint the model of that access for both.
     */
    public function test_a_cloned_access_gets_both_actions(): void {
        $this->require_both_actions();

        $wunderbyte = $this->cloned_config(self::CHAT, 'wunderbyte-trial');
        $this->assertSame('wunderbyte-privat-content', $wunderbyte[wb_action_names::GENERATE_CONTENT]['settings']['model'] ?? null);
        $this->assertSame('wunderbyte-privat', $wunderbyte[wb_action_names::INSPECT_IMAGE]['settings']['model'] ?? null);
        $this->assertSame(self::CHAT, $wunderbyte[wb_action_names::GENERATE_CONTENT]['settings']['endpoint'] ?? null);

        $other = $this->cloned_config('https://ai.example.org/v1/chat/completions', 'model-of-the-site');
        $this->assertSame('model-of-the-site', $other[wb_action_names::GENERATE_CONTENT]['settings']['model'] ?? null);
        $this->assertSame('model-of-the-site', $other[wb_action_names::INSPECT_IMAGE]['settings']['model'] ?? null);
        $this->assertSame(
            'https://ai.example.org/v1/chat/completions',
            $other[wb_action_names::INSPECT_IMAGE]['settings']['endpoint'] ?? null,
        );
    }

    /**
     * An entry is written only for an action the installed provider has, so the configuration fits every provider
     * version.
     */
    public function test_an_action_the_provider_lacks_is_left_out(): void {
        $contentonly = $this->trial_config($this->provisioner_with_provider_actions([wb_action_names::GENERATE_CONTENT]));
        $this->assertArrayHasKey(wb_action_names::GENERATE_CONTENT, $contentonly);
        $this->assertArrayNotHasKey(wb_action_names::INSPECT_IMAGE, $contentonly);

        $neither = $this->trial_config($this->provisioner_with_provider_actions([]));
        $this->assertArrayNotHasKey(wb_action_names::GENERATE_CONTENT, $neither);
        $this->assertArrayNotHasKey(wb_action_names::INSPECT_IMAGE, $neither);
        // The five actions of before are there in every case.
        $this->assertCount(5, $neither);
        $this->assertArrayHasKey(wb_action_names::PLANNER_DECIDE, $neither);
    }

    /**
     * On Moodle's own OpenAI provider (no Wunderbyte provider) nothing is added: it has neither action.
     */
    public function test_the_openai_fallback_is_unchanged(): void {
        if (!class_exists('\\core_ai\\aiactions\\summarise_text')) {
            $this->markTestSkipped('core_ai not available');
        }
        $config = $this->trial_config(null, 'openai');

        $this->assertEqualsCanonicalizing(
            [\core_ai\aiactions\generate_text::class, \core_ai\aiactions\summarise_text::class],
            array_keys($config),
        );
    }
}
