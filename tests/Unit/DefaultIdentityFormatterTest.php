<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Unit;

use BlaxSoftware\LaravelWebSockets\Identity\DefaultIdentityFormatter;
use BlaxSoftware\LaravelWebSockets\Test\Models\User;
use PHPUnit\Framework\TestCase;

class DefaultIdentityFormatterTest extends TestCase
{
    /** @dataProvider subjects */
    public function test_it_names_whoever_is_connected(mixed $subject, string $expected)
    {
        $this->assertSame($expected, (new DefaultIdentityFormatter)->format($subject, '1.1'));
    }

    public static function subjects(): array
    {
        $user = (new User)->forceFill(['id' => 7, 'name' => 'Ada', 'email' => 'ada@example.com']);

        return [
            'nobody' => [null, 'Guest'],
            'no id' => [(object) ['name' => 'Ada'], 'Guest'],
            'empty id' => [['id' => ''], 'Guest'],
            'no fields to read' => ['a string', 'Guest'],
            'model' => [$user, '#7 - Ada - ada@example.com'],
            'object with everything' => [
                (object) ['id' => 7, 'name' => 'Ada', 'username' => 'ada', 'email' => 'ada@example.com'],
                '#7 - Ada | ada - ada@example.com',
            ],
            'array with an id' => [['id' => 'k1'], '#k1'],
        ];
    }
}
