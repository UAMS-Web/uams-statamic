<?php

declare(strict_types=1);

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * The application's Eloquent user model — Laravel's stock auth scaffold.
 *
 * Statamic control-panel users are served by the file user repository
 * (`config/statamic/users.php`), so this Eloquent model is currently unused;
 * it is the binding target the `eloquent` user driver would resolve if enabled.
 */
#[Fillable([
    // An attribute argument never executes, so coverage maps no test to it; UserModelTest pins the list
    // @pest-mutate-ignore: RemoveArrayItem
    'name',
    // An attribute argument never executes, so coverage maps no test to it; UserModelTest pins the list
    // @pest-mutate-ignore: RemoveArrayItem
    'email',
    // An attribute argument never executes, so coverage maps no test to it; UserModelTest pins the list
    // @pest-mutate-ignore: RemoveArrayItem
    'password',
])]
#[Hidden([
    // An attribute argument never executes, so coverage maps no test to it; UserModelTest pins the list
    // @pest-mutate-ignore: RemoveArrayItem
    'password',
    // An attribute argument never executes, so coverage maps no test to it; UserModelTest pins the list
    // @pest-mutate-ignore: RemoveArrayItem
    'remember_token',
])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
