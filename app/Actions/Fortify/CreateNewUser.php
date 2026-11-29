<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use LogicException;

final class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        $user = Cache::lock('registration:first-admin', 30)->block(10, function () use ($input): User {
            return DB::transaction(function () use ($input): User {
                $attributes = [
                    'name' => $input['name'],
                    'email' => $input['email'],
                    'password' => $input['password'],
                ];

                if (! User::query()->exists()) {
                    $attributes['permission_admin'] = true;
                }

                return User::create($attributes);
            });
        });

        throw_unless($user instanceof User, LogicException::class, 'User registration did not return a user.');

        return $user;
    }
}
