<?php

namespace Tests\Feature\Mail;

use App\Facades\Tenancy;
use App\Jobs\Knowledge\EnrichDocumentVersion;
use App\Jobs\Mail\AnswerFromMail;
use App\Jobs\Mail\InterpretEmail;
use App\Jobs\Mail\LearnFromMail;
use App\Models\Account;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reading a mail, answering it and learning from it have a queue of their own:
 * someone waits for the reply, and a document can keep a worker busy for minutes.
 */
class MailQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_mail_never_waits_behind_a_document(): void
    {
        Tenancy::for(Account::factory()->create(), function (): void {
            $this->assertSame('mail', (new InterpretEmail(1))->queue);
            $this->assertSame('mail', (new AnswerFromMail(1))->queue);
            $this->assertSame('mail', (new LearnFromMail(1))->queue);
            $this->assertSame('knowledge', (new EnrichDocumentVersion(1))->queue);
        });

        $supervisors = config('horizon.defaults');

        $this->assertSame(['mail'], $supervisors['supervisor-mail']['queue']);
        $this->assertSame(['knowledge'], $supervisors['supervisor-knowledge']['queue']);
        $this->assertLessThan(config('queue.connections.redis.retry_after'), $supervisors['supervisor-mail']['timeout']);
    }
}
