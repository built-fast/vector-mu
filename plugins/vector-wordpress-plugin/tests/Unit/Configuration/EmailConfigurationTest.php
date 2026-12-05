<?php

declare(strict_types=1);

/*
 * This file is part of Vector WordPress plugin, a fork of Ymir WordPress plugin.
 *
 * Added by Vector (2026). See README.md for a summary of changes.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ymir\Plugin\Tests\Unit\Configuration;

use Ymir\Plugin\Configuration\EmailConfiguration;
use Ymir\Plugin\DependencyInjection\Container;
use Ymir\Plugin\Tests\Unit\TestCase;

class EmailConfigurationTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('VECTOR_MAIL_SENDER');

        parent::tearDown();
    }

    public static function senders(): array
    {
        return [
            'unset' => [null, true],
            'ses' => ['ses', true],
            'wordpress' => ['wordpress', false],
            'unknown' => ['smtp', true],
            'wrong case' => ['WordPress', true],
        ];
    }

    /**
     * @dataProvider senders
     */
    public function testEmailSendingEnabledFollowsVectorMailSender(?string $sender, bool $enabled): void
    {
        putenv(null === $sender ? 'VECTOR_MAIL_SENDER' : 'VECTOR_MAIL_SENDER='.$sender);

        $container = new Container();

        (new EmailConfiguration())->modify($container);

        $this->assertSame($enabled, $container['ymir_is_email_sending_enabled']);
    }
}
