<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;

class PassportClientSeeder extends Seeder
{
    public function run(ClientRepository $clients): void
    {
        $hasPersonalClient = Client::query()
            ->where('revoked', false)
            ->where(function ($query): void {
                $query->where('provider', 'users')->orWhereNull('provider');
            })
            ->get()
            ->contains(fn (Client $client): bool => $client->hasGrantType('personal_access'));

        if (! $hasPersonalClient) {
            $clients->createPersonalAccessGrantClient('PayFlow Personal Access Client', 'users');
        }
    }
}
