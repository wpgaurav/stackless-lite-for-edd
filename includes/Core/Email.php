<?php

namespace StacklessEDD\Core;

defined('ABSPATH') || exit;

/**
 * Base for every email Stackless sends (the WC_Email counterpart). Each email has an on/off switch,
 * subject and heading the store owner edits on Stackless → Emails, and a body template that is
 * wrapped in EDD's own email template (Downloads → Settings → Emails → Template), so Stackless
 * emails look like the store's EDD receipts.
 *
 * A module registers its emails in boot(): Emails::register(new RenewalInvoiceEmail());
 * and sends one with Emails::get('subscription_renewal_invoice')->send($to, $args, $placeholders).
 *
 * Body templates live in templates/{module}/emails/{name}.php, receive $args plus $email and
 * $heading, and print only the body: no header or footer.
 *
 * An email can instead take its subject, heading, text and look from Stackless → Emails (the email
 * templates in Core\Email\Templates, Stackless only): it returns the template's id from
 * designTemplateId() and its placeholder values from designVars(). Its on/off switch (and, for admin
 * emails, its recipients) stay in this email's option and are edited in the template's editor; an email
 * that is always sent returns false from canBeTurnedOff(). While the theme overrides the older body
 * template, that file is still sent, with the editor's subject, heading and closing text (the body's
 * additional_content). A send that lacks the template's required value (see Templates) is not sent.
 */
abstract class Email
{
    /** @var \EDD\Emails\Base|null One EDD mailer for every Stackless email: each instance hooks edd_email_send_before/after. */
    private static $mailer;

    /** The template class of Stackless → Emails (not in every build). */
    private const TEMPLATES = 'StacklessEDD\\Core\\Email\\Templates';

    /** Unique, prefixed by the module: subscription_renewal_invoice, license_expiring… */
    abstract public function id(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** Path under templates/, e.g. "subscriptions/emails/renewal-invoice.php". */
    abstract protected function template(): string;

    abstract protected function defaultSubject(): string;

    abstract protected function defaultHeading(): string;

    /** Module id that owns the email (groups it on Stackless → Emails). */
    abstract public function module(): string;

    /** Customer emails are held on a copy of the live store; admin emails always send. */
    public function isCustomerEmail(): bool
    {
        return true;
    }

    public function enabledByDefault(): bool
    {
        return true;
    }

    /**
     * Whether the store can switch this email off. An email that is always sent when it is needed
     * (such as an invoice you choose to email) returns false, and its editor shows no switch.
     */
    public function canBeTurnedOff(): bool
    {
        return true;
    }

    /** Placeholders the subject and heading accept, for the settings help text. @return string[] */
    public function placeholders(): array
    {
        return ['{site_title}'];
    }

    public function optionName(): string
    {
        return 'stackless_edd_email_' . $this->id();
    }

    /** @return array<string,mixed> */
    public function settings(): array
    {
        $stored = get_option($this->optionName(), []);
        return (is_array($stored) ? $stored : []) + [
            'enabled' => $this->enabledByDefault() ? 'yes' : 'no',
            'subject' => '',
            'heading' => '',
            'recipient' => '',
        ];
    }

    public function isEnabled(): bool
    {
        return $this->settings()['enabled'] === 'yes';
    }

    /** Admin emails: the configured recipients, falling back to EDD's admin notice emails. */
    public function adminRecipients(): string
    {
        $recipient = trim((string) $this->settings()['recipient']);
        if ($recipient !== '') {
            return $recipient;
        }
        $notice = function_exists('edd_get_admin_notice_emails') ? (array) edd_get_admin_notice_emails() : [];
        return $notice ? implode(',', array_map('trim', $notice)) : (string) get_option('admin_email');
    }

    /** @param array<string,string> $placeholders */
    public function subject(array $placeholders = []): string
    {
        $subject = trim((string) $this->settings()['subject']);
        return $this->fill($subject !== '' ? $subject : $this->defaultSubject(), $placeholders);
    }

    /** @param array<string,string> $placeholders */
    public function heading(array $placeholders = []): string
    {
        $heading = trim((string) $this->settings()['heading']);
        return $this->fill($heading !== '' ? $heading : $this->defaultHeading(), $placeholders);
    }

    public function defaults(): array
    {
        return ['subject' => $this->defaultSubject(), 'heading' => $this->defaultHeading()];
    }

    /** The body HTML (no EDD wrapper), for sending and previews. */
    public function body(array $args = [], array $placeholders = []): string
    {
        return stackless_edd_get_template_html($this->template(), $args + [
            'email' => $this,
            'heading' => $this->heading($placeholders),
        ]);
    }

    /** The shared EDD mailer (\EDD\Emails\Base), or null without EDD. */
    public static function eddMailer(): ?\EDD\Emails\Base
    {
        if (!self::$mailer && class_exists(\EDD\Emails\Base::class)) {
            self::$mailer = new \EDD\Emails\Base();
        }
        return self::$mailer;
    }

    /* ----- Stackless → Emails templates ----- */

    /** Id of the template on Stackless → Emails whose wording and design this email sends; '' for none. */
    public function designTemplateId(): string
    {
        return '';
    }

    /**
     * Placeholder values for the template, from the same $args and $placeholders send() gets.
     *
     * @param array<string,mixed>  $args
     * @param array<string,string> $placeholders
     * @return array<string,string>
     */
    protected function designVars(array $args, array $placeholders): array
    {
        return [];
    }

    /**
     * Wording to send instead of the saved wording (a test note), or null for the saved wording.
     *
     * @param array<string,mixed> $args
     * @return array<string,string>|null
     */
    protected function designFields(array $args): ?array
    {
        return null;
    }

    /**
     * Last change to this send's rendered email, such as a subject suffix.
     *
     * @param array<string,string> $email        Templates::render() output.
     * @param array<string,mixed>  $args
     * @param array<string,string> $placeholders
     * @return array<string,string>
     */
    protected function designFinish(array $email, array $args, array $placeholders): array
    {
        return $email;
    }

    /** Whether this email takes its wording and design from Stackless → Emails (its template is registered). */
    public function isDesigned(): bool
    {
        $id = $this->designTemplateId();
        $templates = self::TEMPLATES;
        return $id !== '' && class_exists($templates) && $templates::get($id) !== null;
    }

    /** Edit link of this email: its template's editor when designed, else its settings on Stackless → Emails. */
    public function editUrl(): string
    {
        $args = $this->isDesigned() ? ['template' => $this->designTemplateId()] : ['email' => $this->id()];
        return add_query_arg(['page' => \StacklessEDD\Admin\SettingsPage::EMAILS] + $args, admin_url('admin.php'));
    }

    /**
     * Send the email. $to is an address or comma list; for admin emails pass '' to use adminRecipients().
     *
     * @param array<string,mixed>  $args         template variables
     * @param array<string,string> $placeholders {token} => value for subject and heading
     * @param string[]             $attachments  file paths
     */
    public function send(string $to, array $args = [], array $placeholders = [], array $attachments = []): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }
        $to = $to !== '' ? $to : ($this->isCustomerEmail() ? '' : $this->adminRecipients());
        if ($to === '') {
            return false;
        }
        if ($this->isCustomerEmail() && !LiveStore::allowsCustomerEmail($this->id())) {
            return false;
        }
        if ($this->isDesigned()) {
            $templates = self::TEMPLATES;
            $id = $this->designTemplateId();
            $vars = $this->designVars($args, $placeholders);
            if ($templates::missingRequired($id, $vars)) {
                // A gift card without its code or a download email without a usable link helps nobody.
                Logger::log('emails', sprintf('Email "%s" to %s was not sent: a value it needs is missing.', $this->id(), $to), 'warning');
                return false;
            }
            $designed = $templates::render($id, $vars, $this->designFields($args));
            if (!$designed) {
                return false;
            }
            $designed = $this->designFinish($designed, $args, $placeholders);
            if ($templates::legacyOverride($id, (string) ($designed['format'] ?? 'html')) === '') {
                $sent = (bool) $templates::send($to, $designed, ['template' => $id, 'attachments' => $attachments]);
                if (!$sent) {
                    Logger::log('emails', sprintf('Email "%s" to %s was not sent.', $this->id(), $to), 'warning');
                }
                return $sent;
            }
            // The theme still overrides the older body template: send that, with the editor's subject,
            // heading and closing text.
            $subject = (string) $designed['subject'];
            $heading = (string) $designed['heading'];
            if (array_key_exists('additional_content', $args)) {
                $args['additional_content'] = (string) ($designed['footer'] ?? '');
            }
            $body = stackless_edd_get_template_html($this->template(), $args + ['email' => $this, 'heading' => $heading]);
        } else {
            $subject = $this->subject($placeholders);
            $heading = $this->heading($placeholders);
            $body = $this->body($args, $placeholders);
        }
        $mailer = self::eddMailer();
        if (!$mailer) {
            return (bool) wp_mail($to, $subject, $body, ['Content-Type: text/html; charset=UTF-8'], $attachments);
        }
        $mailer->__set('heading', $heading);
        $sent = (bool) $mailer->send($to, $subject, $body, $attachments);
        if (!$sent) {
            Logger::log('emails', sprintf('Email "%s" to %s was not sent.', $this->id(), $to), 'warning');
        }
        return $sent;
    }

    /** @param array<string,string> $placeholders */
    private function fill(string $text, array $placeholders): string
    {
        $placeholders += ['{site_title}' => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES)];
        return strtr($text, $placeholders);
    }
}
