<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Tests\TestCase;

/** MAIL_MAILER=brevo sends through Brevo's HTTPS API (Render blocks SMTP ports). */
class BrevoMailerTest extends TestCase
{
    public function test_brevo_mailer_uses_the_https_api_transport()
    {
        config(['services.brevo.key' => 'xkeysib-test', 'mail.default' => 'brevo']);

        $transport = Mail::mailer('brevo')->getSymfonyTransport();

        $this->assertInstanceOf(BrevoApiTransport::class, $transport);
        $this->assertStringStartsWith('brevo+api://', (string) $transport);
    }
}
