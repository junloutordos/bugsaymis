<?php

namespace Tests\Support;

use App\Models\User;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;

/** Signs a user in through the Google OAuth callback — the only way into Atlas now that password login is gone. */
trait SignsInWithGoogle
{
    protected function signInViaGoogle(User $user)
    {
        $googleUser = (new SocialiteUser())->map(['id' => (string) $user->id, 'name' => $user->name, 'email' => $user->email]);
        $googleUser->user = ['email' => $user->email, 'email_verified' => true];

        $provider = Mockery::mock();
        $provider->shouldReceive('user')->andReturn($googleUser);

        $factory = Mockery::mock(SocialiteFactory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);
        $this->app->instance(SocialiteFactory::class, $factory);

        return $this->get(route('auth.google.callback'));
    }
}
