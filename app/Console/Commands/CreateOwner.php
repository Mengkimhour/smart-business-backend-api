<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Business;
use App\Models\User;
use App\Services\RoleSetupService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** The first account of a real installation. There is no default password. */
class CreateOwner extends Command
{
    protected $signature = 'sbs:create-owner
        {--business= : Name of the business}
        {--branch=Main Branch : Name of the first branch}
        {--name= : Name of the owner}
        {--email= : Email of the owner}';

    protected $description = 'Create a business with its roles, first branch and owner account';

    public function handle(RoleSetupService $roles): int
    {
        $data = [
            'business' => $this->option('business') ?: $this->ask('Name of the business'),
            'branch' => $this->option('branch'),
            'name' => $this->option('name') ?: $this->ask('Name of the owner'),
            'email' => mb_strtolower(trim((string) ($this->option('email') ?: $this->ask('Email of the owner')))),
            // The password is never an option, because options stay in the shell history.
            'password' => $this->secret('Password of the owner'),
            'password_confirmation' => $this->secret('Repeat the password'),
        ];

        $validator = Validator::make($data, [
            'business' => ['required', 'string', 'max:120'],
            'branch' => ['required', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:'.config('sbs.min_password_length'), 'max:72', 'confirmed'],
        ]);

        if ($validator->fails() || User::findByEmail($data['email'])) {
            $messages = $validator->errors()->all() ?: ['A user with this email already exists.'];
            array_map(fn ($message) => $this->error($message), $messages);

            return self::FAILURE;
        }

        DB::transaction(function () use ($data, $roles) {
            (new PermissionSeeder)->run();

            $business = Business::create([
                'name' => $data['business'],
                'exchange_rate' => config('sbs.default_exchange_rate'),
            ]);
            $branch = Branch::create(['business_id' => $business->id, 'name' => $data['branch'], 'code' => 'BR-01', 'status' => 'active']);

            User::create([
                'business_id' => $business->id, 'branch_id' => $branch->id,
                'role_id' => $roles->createFor($business->fresh())['super_admin']->id,
                'name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'], 'status' => 'active',
            ]);
        });

        Cache::forget('settings:public');
        $this->info("Business \"{$data['business']}\" was created. The owner can sign in now.");

        return self::SUCCESS;
    }
}
