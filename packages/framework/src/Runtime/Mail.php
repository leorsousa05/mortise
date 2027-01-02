<?php
namespace Mortise\Runtime;

/**
 * Sends through PHPMailer on a built site. While developing and testing, the message goes to
 * storage/outbox.jsonl instead, so that nothing reaches a real person by accident.
 */
final class Mail
{
    public static function send(string $to, string $subject, string $text, ?string $replyTo = null): bool
    {
        try {
            // A line break would add headers of a visitor's choosing.
            foreach (['to' => $to, 'replyTo' => $replyTo] as $what => $address) {
                if ($address !== null && !filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    throw new \InvalidArgumentException("'$what' is not an email address");
                }
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $subject)) {
                throw new \InvalidArgumentException('The subject has a line break or another control character');
            }
            if (!Context::$sends) {
                Saved::add('outbox', ['to' => $to, 'subject' => $subject, 'text' => $text, 'replyTo' => $replyTo]);

                return true;
            }
            $file = \Mortise\root('config/mail.php');
            $config = is_file($file) ? require $file : throw new \RuntimeException('config/mail.php is missing');
            $class = 'PHPMailer\PHPMailer\PHPMailer';
            if (!class_exists($class)) {
                throw new \RuntimeException('PHPMailer is not installed: composer require phpmailer/phpmailer');
            }
            $mailer = new $class(true);
            $mailer->isSMTP();
            $mailer->Host = $config['host'];
            $mailer->Port = (int) ($config['port'] ?? 587);
            $mailer->SMTPAuth = true;
            $mailer->Username = $config['username'];
            $mailer->Password = $config['password'];
            // Always encrypted: 465 speaks TLS from the start, the others switch to it.
            $mailer->SMTPSecure = $mailer->Port === 465 ? $class::ENCRYPTION_SMTPS : $class::ENCRYPTION_STARTTLS;
            // A visitor waits for this.
            $mailer->Timeout = 10;
            $mailer->CharSet = 'UTF-8';
            $mailer->setFrom($config['from'] ?? $config['username']);
            $mailer->addAddress($to);
            if ($replyTo !== null) {
                $mailer->addReplyTo($replyTo);
            }
            $mailer->Subject = $subject;
            $mailer->Body = $text;
            $mailer->send();

            return true;
        } catch (\Throwable $e) {
            error_log("Mail not sent: {$e->getMessage()}");

            return false;
        }
    }
}
