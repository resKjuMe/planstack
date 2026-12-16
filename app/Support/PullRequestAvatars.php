<?php

namespace App\Support;

use App\Models\PullRequest;
use App\Models\User;
use App\Support\Jira\JiraActivity;
use App\Support\Jira\JiraRequestFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

/**
 * Jira-Avatare der PR-Autoren für die PR-Liste, mit dem Jira-Zugang des
 * Betrachters; ohne Zugang leer.
 */
class PullRequestAvatars
{
    /**
     * @param  Collection<int, PullRequest>  $pullRequests  mit geladenem `author`
     * @return array<int, string> PR-ID => Avatar-URL
     */
    public static function for(User $viewer, Collection $pullRequests): array
    {
        if (! $viewer->hasJiraCredentials()) {
            return [];
        }

        $jira = JiraActivity::for($viewer);
        $byAuthor = [];
        $avatars = [];
        foreach ($pullRequests as $pr) {
            $name = $pr->author?->name ?? GitHubLogin::displayName((string) $pr->author_login);
            $key = $pr->author_id !== null ? 'user:'.$pr->author_id : 'name:'.$name;
            if (! array_key_exists($key, $byAuthor)) {
                try {
                    $byAuthor[$key] = $jira->avatarFor($pr->author, $name);
                } catch (JiraRequestFailed|ConnectionException) {
                    $byAuthor[$key] = null;
                }
            }
            if ($byAuthor[$key] !== null) {
                $avatars[$pr->id] = $byAuthor[$key];
            }
        }

        return $avatars;
    }
}
