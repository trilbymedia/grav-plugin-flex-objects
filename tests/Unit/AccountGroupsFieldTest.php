<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Plugin\FlexObjectsPlugin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
}
