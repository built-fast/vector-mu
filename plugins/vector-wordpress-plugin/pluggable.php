<?php

declare(strict_types=1);

/*
 * This file is part of Ymir WordPress plugin.
 *
 * (c) Carl Alexander <support@ymirapp.com>
 * Modified by Vector (2026). See README.md for a summary of changes.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPMailer\PHPMailer\Exception;
use Ymir\Plugin\Email\Email;
use Ymir\Plugin\Email\EmailClientInterface;
use Ymir\Plugin\Plugin;
use Ymir\Plugin\Support\Collection;

/**
 * Pluggable functions used by the Ymir plugin.
 */
global $pagenow, $ymir;

if ($ymir->isEmailSendingEnabled() && function_exists('wp_mail') && !in_array($pagenow, ['plugins.php', 'update-core.php'], true)) {
    add_filter('ymir_admin_notices', function ($notices) {
        if ($notices instanceof Collection) {
            $notices[] = [
                'message' => 'Sending emails using SES is disabled because the "wp_mail" function was already overridden by another plugin.',
                'type' => 'warning',
            ];
        }

        return $notices;
    });
} elseif ($ymir->isEmailSendingEnabled() && !$ymir->isUsingVanityDomain() && !function_exists('wp_mail')) {
    /**
     * Send email using the cloud provider email client.
     */
    function wp_mail($to, $subject, $message, $headers = '', $attachments = []): bool
    {
        try {
            global $ymir;

            $attributes = apply_filters('wp_mail', compact('to', 'subject', 'message', 'headers', 'attachments'));

            // As core's wp_mail() does, let a "pre_wp_mail" filter short-circuit the send.
            $preWpMail = apply_filters('pre_wp_mail', null, $attributes);

            if (null !== $preWpMail) {
                return (bool) $preWpMail;
            }

            if (!$ymir instanceof Plugin) {
                throw new \RuntimeException('Vector plugin isn\'t active');
            }

            $client = $ymir->getContainer()->offsetGet('email_client');
            $email = $ymir->getContainer()->offsetGet('email');

            if (!$client instanceof EmailClientInterface) {
                throw new \RuntimeException('Unable to get the email client');
            } elseif (!$email instanceof Email) {
                throw new \RuntimeException('Unable to create an email object');
            }

            $email->to($attributes['to'] ?? $to);
            $email->subject($attributes['subject'] ?? $subject);
            $email->body($attributes['message'] ?? $message);
            $email->headers($attributes['headers'] ?? $headers);
            $email->attachments($attributes['attachments'] ?? $attachments);

            $client->sendEmail($email);

            return true;
        } catch (\Exception $exception) {
            $errorData = compact('to', 'subject', 'message', 'headers', 'attachments');

            if ($exception instanceof Exception) {
                $errorData['phpmailer_exception_code'] = $exception->getCode();
            }

            do_action('wp_mail_failed', new WP_Error('wp_mail_failed', $exception->getMessage(), $errorData));

            return false;
        }
    }
}
