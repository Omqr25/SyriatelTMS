<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuestRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_attempts_have_separate_minute_and_hour_limits_per_ip(): void
    {
        $url = '/api/v1/application';
        $this->freezeTime();

        for ($minute = 0; $minute < 4; $minute++) {
            for ($i = 0; $i < 5; $i++) {
                $this->postJson($url)->assertUnprocessable();
            }

            if ($minute === 0) {
                $this->postJson($url, [], ['Accept-Language' => 'ar'])
                    ->assertTooManyRequests()->assertHeader('Retry-After', '60')
                    ->assertJsonPath('message', __('messages.too_many_requests', [], 'ar'));
            }
            $this->travel(1)->minute();
        }

        $this->postJson($url)->assertTooManyRequests()->assertHeader('Retry-After', '3360')
            ->assertJsonPath('message', __('messages.too_many_requests', [], 'en'));
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->postJson($url)->assertUnprocessable();
        $this->travel(56)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson($url)->assertUnprocessable();
    }

    public function test_program_reads_have_independent_limits(): void
    {
        $this->freezeTime();
        foreach (['openProgram' => 60, '1/checkProgramStatus' => 30] as $path => $limit) {
            $url = '/api/v1/training_program/'.$path;
            for ($i = 0; $i < $limit; $i++) {
                $this->getJson($url)->assertNotFound();
            }
            $this->getJson($url)->assertTooManyRequests()->assertHeader('Retry-After', '60');
        }
    }
}
