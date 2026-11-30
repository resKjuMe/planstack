<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Concerns\OrganizationAuditMetadata;
use Database\Factories\UserFactory;
use iamfarhad\LaravelAuditLog\Traits\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'locale', 'notification_display', 'pull_requests_grouped'])]
#[Hidden(['password', 'remember_token', 'jira_api_token'])]
class User extends Authenticatable
{
    use Auditable, OrganizationAuditMetadata {
        OrganizationAuditMetadata::getAuditMetadata insteadof Auditable;
    }

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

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
            'pull_requests_grouped' => 'boolean',
            'jira_api_token' => 'encrypted',
        ];
    }

    /** Der Jira-Token gehört nicht ins Audit-Log. */
    protected $auditExclude = ['jira_api_token'];

    /** PR-Insights enthalten Auswertungen über Kollegen — nur für freigeschaltete E-Mails. */
    public function canSeePrInsights(): bool
    {
        $emails = array_map('strtolower', (array) config('planstack.pr_insights.emails', []));

        return in_array(strtolower((string) $this->email), $emails, true);
    }

    public function hasJiraCredentials(): bool
    {
        return filled($this->jira_base_url) && filled($this->jira_email) && filled($this->jira_api_token);
    }

    /**
     * Der sprechende URL-Schlüssel wird beim Speichern aus dem Namen abgeleitet,
     * solange er nicht ausdrücklich gesetzt ist — so hat JEDER Nutzer einen (auch
     * neu angelegte), ohne dass jede Aufrufstelle daran denken muss. Beim
     * Umbenennen wandert die URL mit; alte Links laufen dann ins Leere, was
     * gegenüber einem Schlüssel, der nicht mehr zum Namen passt, das kleinere
     * Übel ist.
     */
    protected static function booted(): void
    {
        static::saving(function (self $user) {
            if ($user->slug === null || $user->isDirty('name')) {
                $user->syncSlug();
            }
        });
    }

    /**
     * Setzt `slug` aus dem Namen (Fallback: lokaler Teil der E-Mail) und hängt bei
     * Gleichnamigkeit einen Zähler an, damit die Spalte eindeutig bleibt.
     */
    public function syncSlug(): void
    {
        $base = Str::slug((string) $this->name)
            ?: Str::slug(Str::before((string) $this->email, '@'))
            ?: 'user';

        $slug = $base;
        $suffix = 2;

        while (static::query()
            ->where('slug', $slug)
            ->when($this->exists, fn ($q) => $q->whereKeyNot($this->getKey()))
            ->exists()
        ) {
            $slug = $base.'-'.$suffix++;
        }

        $this->slug = $slug;
    }

    /**
     * The organization this user belongs to (at most one), or null.
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Projects owned (created) by this user.
     */
    public function ownedProjects(): HasMany
    {
        return $this->hasMany(Project::class, 'created_by_id');
    }

    /**
     * Projects this user is assigned to (n:m via users_to_projects), incl. role.
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'users_to_projects', 'user_id', 'project_id')
            ->using(ProjectMembership::class)
            ->withPivot(['id', 'role'])
            ->withTimestamps();
    }

    /**
     * Tasks created by this user.
     */
    public function createdTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'created_by_id');
    }

    /**
     * Tasks currently claimed by this user.
     */
    public function claimedTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'claimed_by_id');
    }

    /**
     * Teams created by this user.
     */
    public function ownedTeams(): HasMany
    {
        return $this->hasMany(Team::class, 'created_by_id');
    }

    /**
     * Teams this user belongs to.
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'users_to_teams', 'user_id', 'team_id')
            ->withTimestamps();
    }

    /**
     * Initialen des Namens („Christian Mietze" → „CM").
     *
     * Gebraucht dort, wo neben einem Session-Label knapp erkennbar sein muss, WER
     * die Session betreibt: mehrere Personen fahren Worker unter gleich aufgebauten
     * Labels (`fix TXSAFE/GAP-MassRun`), im Board waeren die sonst nicht
     * unterscheidbar.
     *
     * Erster + letzter Namensteil, nicht alle: „Anna von der Wiese" ergibt so „AW"
     * und nicht „AVD" — Namenspartikel tragen keine Unterscheidungskraft, und zwei
     * Buchstaben halten das Praefix auf einer Karte kurz. Einteilige Namen ergeben
     * einen Buchstaben.
     */
    public function initials(): string
    {
        $parts = array_values(array_filter(
            preg_split('/\s+/', trim((string) $this->name)) ?: [],
            static fn (string $part): bool => $part !== '',
        ));

        if ($parts === []) {
            return '';
        }

        $letter = static fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1));

        return count($parts) === 1
            ? $letter($parts[0])
            : $letter($parts[0]).$letter($parts[count($parts) - 1]);
    }
}
