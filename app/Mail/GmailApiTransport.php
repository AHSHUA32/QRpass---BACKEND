<?php
namespace App\Mail;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Exception\TransportException;

final class GmailApiTransport extends AbstractTransport
{
    public function __toString(): string { return 'gmail-api'; }

    protected function doSend(SentMessage $message): void
    {
        $settings = config('services.gmail_api');
        foreach (['client_id', 'client_secret', 'refresh_token', 'sender'] as $key) {
            if (empty($settings[$key])) {
                throw new TransportException('Gmail API configuration missing: '.$key);
            }
        }
        try {
            $token = Http::asForm()->connectTimeout(10)->timeout(25)->post('https://oauth2.googleapis.com/token', [
                'client_id' => $settings['client_id'],
                'client_secret' => $settings['client_secret'],
                'refresh_token' => $settings['refresh_token'],
                'grant_type' => 'refresh_token',
            ]);
            if (!$token->successful() || !is_string($token->json('access_token')) || !$token->json('access_token')) {
                throw new TransportException('Gmail OAuth token refresh failed (HTTP '.$token->status().').');
            }
            $raw = rtrim(strtr(base64_encode($message->getMessage()->toString()), '+/', '-_'), '=');
            $response = Http::withToken($token->json('access_token'))->connectTimeout(10)->timeout(25)
                ->post('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', ['raw' => $raw]);
            if (!$response->successful() || !$response->json('id')) {
                throw new TransportException('Gmail API sending failed (HTTP '.$response->status().').');
            }
        } catch (TransportException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new TransportException('Gmail API connection failed.');
        }
    }
}
