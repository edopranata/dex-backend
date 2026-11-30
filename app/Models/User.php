<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\ResetPassword;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password', 'balance_usd', 'is_admin', 'notification_preferences'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /**
     * Paper accounts that buy signals automatically, one per way of choosing them, so their results
     * can be compared. They cannot log in. An account with chains only follows tokens on those chains and
     * pays the network's gas on every swap, to help choose which chain's wallet to use with real money.
     *
     * @var array<string, array{email: string, name: string, label: string, recommendations: list<string>, chains?: list<string>}>
     */
    public const AUTO_FOLLOW_ACCOUNTS = [
        'all' => ['email' => 'auto-follow@system.invalid', 'name' => 'Auto-follow (sistem)', 'label' => 'Gabungan', 'recommendations' => ['BUY', 'STRONG_BUY']],
        'strong_buy' => ['email' => 'auto-follow-strong-buy@system.invalid', 'name' => 'Auto-follow Strong Buy (sistem)', 'label' => 'Hanya Strong Buy', 'recommendations' => ['STRONG_BUY']],
        'buy' => ['email' => 'auto-follow-buy@system.invalid', 'name' => 'Auto-follow Buy (sistem)', 'label' => 'Hanya Buy', 'recommendations' => ['BUY']],
        'solana' => ['email' => 'auto-follow-solana@system.invalid', 'name' => 'Auto-follow Solana (sistem)', 'label' => 'Solana', 'recommendations' => ['BUY', 'STRONG_BUY'], 'chains' => ['solana']],
        'bsc' => ['email' => 'auto-follow-bsc@system.invalid', 'name' => 'Auto-follow BNB Chain (sistem)', 'label' => 'BNB Chain', 'recommendations' => ['BUY', 'STRONG_BUY'], 'chains' => ['bsc']],
        'ethereum' => ['email' => 'auto-follow-ethereum@system.invalid', 'name' => 'Auto-follow Ethereum (sistem)', 'label' => 'Ethereum', 'recommendations' => ['BUY', 'STRONG_BUY'], 'chains' => ['ethereum']],
        // Experiment (owner, 30 Nov 2026): the Strong Buy account with nearer targets, 1, 1.5 and 2R from its own fill
        // instead of the signal's 1.5/2.5/4R; the signals, stop, breakeven and exits stay the same. Studi TP
        // dex/review/hasil-30nov-tp.md: 1/1,5/2R -0.06R vs -0.10R per trade over 96 Strong Buys, still negative.
        'strong_buy_tp_near' => ['email' => 'auto-follow-tp-near@system.invalid', 'name' => 'Auto-follow Strong Buy TP 1/1,5/2R (sistem)', 'label' => 'Strong Buy, TP 1/1,5/2R (eksperimen)', 'recommendations' => ['STRONG_BUY'], 'tp_r' => [1.0, 1.5, 2.0]],
    ];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'balance_usd' => 'float',
            'is_admin' => 'boolean',
            'is_system' => 'boolean',
            'must_change_password' => 'boolean',
            'temporary_password_expires_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'telegram_linked_at' => 'datetime',
            'notification_preferences' => 'array',
        ];
    }

    /**
     * The paper account that follows every signal (created on first use; it cannot log in).
     */
    public static function autoFollower(string $key = 'all'): self
    {
        $account = self::AUTO_FOLLOW_ACCOUNTS[$key];

        return static::query()->where('email', $account['email'])->first()
            ?? tap(new static, fn (self $user) => $user->forceFill([
                'name' => $account['name'],
                'email' => $account['email'],
                'password' => Str::random(64),
                'balance_usd' => config('market.simulator.starting_balance'),
                'is_system' => true,
            ])->save());
    }

    /**
     * This account's entry in AUTO_FOLLOW_ACCOUNTS, or null for a person.
     *
     * @return array<string, mixed>|null
     */
    public function autoFollowDefinition(): ?array
    {
        return $this->is_system ? collect(self::AUTO_FOLLOW_ACCOUNTS)->firstWhere('email', $this->email) : null;
    }

    /**
     * Gas this account pays per swap on the token's chain: only the per-chain auto-follow accounts, so the
     * other accounts stay comparable with their history.
     */
    public function gasPerSwapUsd(Token $token): float
    {
        if (! $this->is_system) {
            return 0.0;
        }

        $definition = $this->autoFollowDefinition();

        return isset($definition['chains']) ? (float) config("market.autofollow.gas_usd.{$token->chain_id}", 0) : 0.0;
    }

    /**
     * Send the "lupa password" link in Indonesian, pointing at the SPA's reset page.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPassword($token));
    }

    /**
     * A temporary password from an admin that was not replaced in time can no longer be used.
     */
    public function temporaryPasswordExpired(): bool
    {
        return $this->must_change_password && $this->temporary_password_expires_at?->isPast() === true;
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    public function hasTelegram(): bool
    {
        return $this->telegram_chat_id !== null;
    }

    /**
     * Saved preferences on top of the defaults, so new options get a sensible value.
     *
     * @return array{signals: bool, signal_updates: bool, risk: bool, watchlist: bool, system: bool, daily_summary: bool, signal_min: string, daily_summary_hour: int, quiet_start_hour: int, quiet_end_hour: int}
     */
    public function notificationSettings(): array
    {
        return array_replace(config('market.telegram.defaults'), array_intersect_key($this->notification_preferences ?? [], config('market.telegram.defaults')));
    }

    /**
     * Whether this user should receive the given Telegram notification type. Operational alerts are for admins only.
     */
    public function wantsTelegram(string $type): bool
    {
        if (! $this->hasTelegram() || ($type === 'system' && ! $this->is_admin)) {
            return false;
        }

        return (bool) ($this->notificationSettings()[$type] ?? false);
    }

    /**
     * @return HasMany<Position, $this>
     */
    public function positions(): HasMany
    {
        return $this->hasMany(Position::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
