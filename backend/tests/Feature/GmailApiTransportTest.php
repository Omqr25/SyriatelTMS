<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class GmailApiTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'gmail-api',
            'mail.from.address' => 'sender@example.org',
            'mail.mailers.gmail-api.client_id' => 'test-client',
            'mail.mailers.gmail-api.client_secret' => 'test-secret',
            'mail.mailers.gmail-api.refresh_token' => 'test-refresh',
        ]);
        Http::preventStrayRequests();
    }

    public function test_laravel_sends_mime_and_reuses_the_oauth_token(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'test-access', 'expires_in' => 3600]),
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => Http::response(['id' => 'test-message']),
        ]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            Mail::raw('Interview details', fn ($mail) => $mail->to('applicant@example.org')->bcc('audit@example.org')->subject('Interview'));
        }

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === 'test-refresh');
        Http::assertSent(function (Request $request) {
            if (! $request->hasHeader('Authorization', 'Bearer test-access')) {
                return false;
            }

            $mime = base64_decode(strtr($request['raw'], '-_', '+/'), true);

            return str_contains($mime, 'To: applicant@example.org')
                && str_contains($mime, 'Bcc: audit@example.org')
                && str_contains($mime, 'Interview details');
        });
    }

    public function test_oauth_failure_surfaces_without_exposing_the_response_body(): void
    {
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['detail' => 'private-response'], 400)]);

        try {
            Mail::raw('Interview details', fn ($mail) => $mail->to('applicant@example.org'));
            $this->fail('Expected an OAuth transport failure.');
        } catch (TransportException $error) {
            $this->assertSame('Google OAuth could not refresh the Gmail access token (HTTP 400).', $error->getMessage());
        }

        Http::assertSentCount(1);
    }
}
