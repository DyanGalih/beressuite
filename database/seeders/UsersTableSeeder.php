<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Silber\Bouncer\BouncerFacade;
use Vinkla\Hashids\Facades\Hashids;

class UsersTableSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $email = app()->environment('testing')
            ? 'test@example.test'
            : config('services.seed_admin.email');
        $password = app()->environment('testing')
            ? Str::random(40)
            : config('services.seed_admin.password');

        if (! filled($email) || ! filled($password)) {
            return;
        }

        $user = User::where('email', $email)->first();

        if ($user) {
            return;
        }

        $user = User::create([
            'email' => $email,
            'name' => 'Jane Doe',
            'role' => 'super admin',
            'password' => $password,
        ]);

        $company = Company::create([
            'name' => 'xyz',
            'owner_id' => $user->id,
            'slug' => 'xyz'
        ]);

        $company->unique_hash = Hashids::connection(Company::class)->encode($company->id);
        $company->save();
        $company->setupDefaultData();
        $user->companies()->attach($company->id);
        BouncerFacade::scope()->to($company->id);

        $user->assign('super admin');

        Setting::setSetting('profile_complete', 0);
    }
}
