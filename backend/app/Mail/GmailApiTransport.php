<?php

namespace App\Mail;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class GmailApiTransport extends AbstractTransport
{
    private ?string $accessToken = null;

    private int $refreshAt = 0;

    public function __construct(private readonly array $config)
    {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'gmail-api';
    }

    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();
        if (! $email instanceof Email) {
            throw new TransportException('Gmail API transport requires a structured email message.');
        }

        $address = static fn (Address $address): string => $address->getAddress();
        $headerRecipients = array_map($address, [...$email->getTo(), ...$email->getCc(), ...$email->getBcc()]);
        $envelopeRecipients = array_map($address, $message->getEnvelope()->getRecipients());
        if (array_diff($headerRecipients, $envelopeRecipients) || array_diff($envelopeRecipients, $headerRecipients)) {
            throw new TransportException('Gmail API transport requires email headers and envelope recipients to match.');
        }

        // Symfony removes Bcc from the serialized message. Gmail needs it to route blind copies.
        $bcc = $email->getHeaders()->get('Bcc');
        $mime = ($bcc && $email->getBcc() ? $bcc->toString()."\r\n" : '').$message->toString();
        $encoded = rtrim(strtr(base64_encode($mime), '+/', '-_'), '=');

        try {
            $response = Http::withToken($this->token())
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(12)
                ->post('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', ['raw' => $encoded]);
        } catch (ConnectionException) {
            throw new TransportException('Could not connect to the Gmail API.');
        }

        if ($response->status() === 401) {
            $this->accessToken = null;
        }

        if (! $response->successful() || ! is_string($response->json('id')) || $response->json('id') === '') {
            throw new TransportException("Gmail API did not confirm delivery (HTTP {$response->status()}).");
        }

        $message->setMessageId($response->json('id'));
    }

    private function token(): string
    {
        if ($this->accessToken !== null && time() < $this->refreshAt) {
            return $this->accessToken;
        }

        foreach (['client_id', 'client_secret', 'refresh_token'] as $key) {
            if (blank($this->config[$key] ?? null)) {
                throw new TransportException("Gmail API configuration is missing {$key}.");
            }
        }

        try {
            $response = Http::asForm()
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(10)
                ->post('https://oauth2.googleapis.com/token', [
                    'grant_type' => 'refresh_token',
                    'client_id' => $this->config['client_id'],
                    'client_secret' => $this->config['client_secret'],
                    'refresh_token' => $this->config['refresh_token'],
                ]);
        } catch (ConnectionException) {
            throw new TransportException('Could not connect to Google OAuth.');
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new TransportException("Google OAuth could not refresh the Gmail access token (HTTP {$response->status()}).");
        }

        $this->accessToken = $token;
        $this->refreshAt = time() + max(0, (int) $response->json('expires_in', 0) - 60);

        return $token;
    }
}
