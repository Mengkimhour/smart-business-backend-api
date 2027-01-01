<?php

namespace App\Console\Commands;

use App\Models\UserInvitation;
use Illuminate\Console\Command;

/** The link is stored (encrypted) only to send it again. An expired invitation does not need it. */
class ForgetInvitationLinks extends Command
{
    protected $signature = 'invitations:forget-links';

    protected $description = 'Remove the stored links of expired invitations (the invitations stay)';

    public function handle(): int
    {
        $count = UserInvitation::withoutGlobalScopes()->whereNotNull('token_encrypted')->where('expires_at', '<=', now())->update(['token_encrypted' => null]);
        $this->info("Removed {$count} link(s).");

        return self::SUCCESS;
    }
}
