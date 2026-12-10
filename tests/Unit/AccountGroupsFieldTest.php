<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Plugin\FlexObjectsPlugin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\Event\Event;

/**
 * The account form's `groups` select becomes the relation picker in Admin2, wherever it sits in the form, with the
 * same options and value.
 */
class AccountGroupsFieldTest extends TestCase
{
    #[Test]
    public function the_groups_select_becomes_a_relation_to_user_groups(): void
    {
        $options = [['value' => 'editors', 'label' => 'Editors']];
        $fields = [
            ['name' => 'username', 'type' => 'text'],
            ['name' => 'security', 'type' => 'section', 'fields' => [
                ['name' => 'groups', 'type' => 'select', 'multiple' => true, 'options' => $options],
                ['name' => 'access', 'type' => 'permissions'],
            ]],
        ];

        $out = FlexObjectsPlugin::groupsAsRelation($fields);

        $groups = $out[1]['fields'][0];
        self::assertSame('relation', $groups['type']);
        self::assertSame('user-groups', $groups['to']);
        self::assertTrue($groups['multiple']);
        self::assertSame($options, $groups['options']);
        self::assertSame($fields[0], $out[0]);
        self::assertSame($fields[1]['fields'][1], $out[1]['fields'][1]);
    }

    #[Test]
    public function a_groups_field_of_another_type_is_left_alone(): void
    {
        $fields = [['name' => 'groups', 'type' => 'text']];

        self::assertSame($fields, FlexObjectsPlugin::groupsAsRelation($fields));
    }

    /**
     * Only the account form changes, and only with an Admin2 that has the picker: none installed or enabled, or an
     * older one, keeps the select.
     */
    #[Test]
    public function the_account_form_changes_only_with_an_admin2_that_has_the_picker(): void
    {
        $plugin = new class ('flex-objects', $this->createMock(Grav::class), new Config([])) extends FlexObjectsPlugin {
            public static ?string $admin2 = null;

            protected static function admin2Version(): ?string
            {
                return static::$admin2;
            }
        };
        $fields = [['name' => 'groups', 'type' => 'select', 'options' => []]];
        $resolve = static function (string $context) use ($plugin, $fields): string {
            $event = new Event(['context' => $context, 'fields' => $fields]);
            $plugin->onApiBlueprintResolved($event);

            return $event['fields'][0]['type'];
        };

        foreach ([null => 'select', '2.2.31' => 'select', '2.2.32' => 'relation', '2.3.0' => 'relation'] as $version => $type) {
            $plugin::$admin2 = $version === '' ? null : (string) $version;
            self::assertSame($type, $resolve('account'), 'Admin2 ' . ($version ?: 'missing or disabled'));
        }

        $plugin::$admin2 = '2.2.32';
        self::assertSame('select', $resolve('user-edit'), 'other blueprints are left alone');
    }
}
