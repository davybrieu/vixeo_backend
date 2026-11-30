<?php

use App\Models\MessageBlock;
use App\Models\Profile;
use App\Models\Report;
use App\Models\SocialNotification;
use App\Models\TitleComment;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\V1\Catalog\TmdbFixtures as Tmdb;

/*
 * Comments on a movie or a TV show, as on Twitter (docs/social.md): comments on the title, replies
 * to any comment (a thread), J'aime, notifications, reports, privacy and blocks.
 */

beforeEach(function () {
    config([
        'services.tmdb.token' => 'test-token',
        'services.tmdb.api_key' => null,
        'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
    ]);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        if (preg_match('#/3/movie/(\d+)\?#', $request->url(), $m) === 1) {
            $id = (int) $m[1];

            return Http::response(['id' => $id, 'title' => $id === 550 ? 'Fight Club' : "Film {$id}"] + Tmdb::movieDetails());
        }
        if (preg_match('#/3/tv/(\d+)\?#', $request->url(), $m) === 1) {
            return Http::response(['id' => (int) $m[1]] + Tmdb::showDetails());
        }

        return Http::response(['results' => []]);
    });
});

function commenter(string $username, array $attributes = []): Profile
{
    return Profile::factory()->for(User::factory())->create(['username' => $username, ...$attributes]);
}

/** Acts as the account of [profile]. */
function asCommenter(Profile $profile): mixed
{
    Sanctum::actingAs($profile->user);

    return test();
}

function commentOn(Profile $author, string $body, ?int $parent = null, string $title = 'movie/550'): int
{
    return (int) asCommenter($author)->postJson("/api/v1/social/titles/{$title}/comments", array_filter([
        'body' => $body,
        'parent_id' => $parent,
    ]))->assertCreated()->json('data.id');
}

it('comments a title, answers a comment and shows the conversation, as on Twitter', function () {
    $lea = commenter('lea');
    $max = commenter('max');

    $response = asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', [
        'body' => '  Le twist final, quel choc.  ',
        'contains_spoilers' => true,
    ])->assertCreated();
    expect($response->json('data'))->toMatchArray([
        'parent_id' => null,
        'body' => 'Le twist final, quel choc.',
        'contains_spoilers' => true,
        'likes_count' => 0,
        'replies_count' => 0,
        'liked' => false,
        'is_mine' => true,
        'can_delete' => true,
        // The title's name is kept with the comment (notifications, export).
        'title' => ['type' => 'movie', 'id' => 550, 'title' => 'Fight Club'],
    ])->and($response->json('data.author.username'))->toBe('lea');
    $first = (int) $response->json('data.id');

    $reply = commentOn($max, 'Je ne l’avais pas vu venir !', $first);
    $answer = commentOn($lea, 'Personne ne le voit venir.', $reply);

    // The title's comments: not the replies, with their number of replies.
    $page = asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk();
    expect($page->json('data'))->toHaveCount(1)
        ->and($page->json('data.0.id'))->toBe($first)
        ->and($page->json('data.0.replies_count'))->toBe(1)
        ->and($page->json('data.0.is_mine'))->toBeFalse()
        ->and($page->json('meta'))->toBe(['current_page' => 1, 'last_page' => 1, 'total' => 1]);

    // The replies, the oldest first.
    asCommenter($max)->getJson("/api/v1/social/title-comments/{$first}/replies")->assertOk()
        ->assertJsonPath('data.0.id', $reply)->assertJsonPath('data.0.parent_id', $first);

    // A reply with what it answers, the first comment first.
    $thread = asCommenter($max)->getJson("/api/v1/social/title-comments/{$answer}")->assertOk();
    expect($thread->json('data.id'))->toBe($answer)
        ->and(array_column($thread->json('ancestors'), 'id'))->toBe([$first, $reply])
        ->and($thread->json('title'))->toBe(['type' => 'movie', 'id' => 550, 'title' => 'Fight Club']);

    // « Commentaires » on the title page counts the replies too.
    asCommenter($max)->getJson('/api/v1/social/titles/movie/550')->assertOk()->assertJsonPath('data.comments_count', 3);

    // Another title: nothing.
    asCommenter($max)->getJson('/api/v1/social/titles/tv/1399/comments')->assertOk()->assertJsonCount(0, 'data');
});

it('notifies the author of a comment answered or liked, once per J\'aime', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $first = commentOn($lea, 'Chef-d’œuvre.');

    $reply = commentOn($max, 'Tellement d’accord.', $first);
    $notification = SocialNotification::query()->where('profile_id', $lea->id)->sole();
    expect($notification->type)->toBe(SocialNotification::TITLE_COMMENT_REPLY)
        ->and($notification->title_comment_id)->toBe($reply)
        ->and(SocialNotification::query()->where('profile_id', $max->id)->count())->toBe(0);

    asCommenter($max)->putJson("/api/v1/social/title-comments/{$first}/like")->assertOk()
        ->assertExactJson(['liked' => true, 'likes_count' => 1]);
    asCommenter($max)->putJson("/api/v1/social/title-comments/{$first}/like")->assertOk()
        ->assertJsonPath('likes_count', 1);
    expect(SocialNotification::query()->where('type', SocialNotification::TITLE_COMMENT_LIKE)->count())->toBe(1);

    asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()
        ->assertJsonPath('data.0.liked', true)->assertJsonPath('data.0.likes_count', 1);

    // The page of notifications gives the comment (its thread opens) and its title.
    $list = asCommenter($lea)->getJson('/api/v1/notifications')->assertOk();
    $like = collect($list->json('data'))->firstWhere('type', 'title_comment_like');
    $answered = collect($list->json('data'))->firstWhere('type', 'title_comment_reply');
    expect($like['title_comment'])->toMatchArray(['id' => $first, 'type' => 'movie', 'tmdb_id' => 550, 'title' => 'Fight Club'])
        ->and($answered['title_comment'])->toMatchArray(['id' => $reply, 'body' => 'Tellement d’accord.']);

    // No longer liked: the J'aime and its notification go away.
    asCommenter($max)->deleteJson("/api/v1/social/title-comments/{$first}/like")->assertOk()
        ->assertExactJson(['liked' => false, 'likes_count' => 0]);
    expect(SocialNotification::query()->where('type', SocialNotification::TITLE_COMMENT_LIKE)->count())->toBe(0);
});

it('sorts the comments by popularity or date, 20 per page', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $ids = [];
    foreach (range(1, 21) as $i) {
        $ids[] = commentOn($lea, "Commentaire {$i}");
    }
    asCommenter($max)->putJson("/api/v1/social/title-comments/{$ids[3]}/like")->assertOk();

    $popular = asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk();
    expect($popular->json('data'))->toHaveCount(20)
        ->and($popular->json('data.0.id'))->toBe($ids[3])
        ->and($popular->json('meta.last_page'))->toBe(2)
        ->and($popular->json('meta.total'))->toBe(21);

    asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments?sort=recent')->assertOk()
        ->assertJsonPath('data.0.id', $ids[20]);
    asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments?sort=recent&page=2')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[0]);
});

it('lets only its author delete a comment, with its replies', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $first = commentOn($lea, 'Premier.');
    $reply = commentOn($max, 'Réponse.', $first);
    $deeper = commentOn($lea, 'Plus loin.', $reply);
    $other = commentOn($max, 'Autre réponse.', $first);

    asCommenter($max)->deleteJson("/api/v1/social/title-comments/{$first}")->assertForbidden();

    // A reply deleted: one reply less on what it answered.
    asCommenter($max)->deleteJson("/api/v1/social/title-comments/{$other}")->assertNoContent();
    expect(TitleComment::query()->find($first)->replies_count)->toBe(1);

    // The comment deleted: its whole conversation with it, and its notifications.
    asCommenter($lea)->deleteJson("/api/v1/social/title-comments/{$first}")->assertNoContent();
    expect(TitleComment::query()->whereKey([$first, $reply, $deeper])->count())->toBe(0)
        ->and(SocialNotification::query()->whereNotNull('title_comment_id')->count())->toBe(0);
    asCommenter($max)->getJson("/api/v1/social/title-comments/{$reply}")->assertNotFound();
});

it('keeps private, blocked, suspended and hidden comments out of sight', function () {
    $lea = commenter('lea', ['is_private' => true]);
    $max = commenter('max');
    $eve = commenter('eve');
    $private = commentOn($lea, 'Réservé à mes abonnés.');
    $public = commentOn($max, 'Pour tout le monde.');

    // Not a follower of Léa: her comment isn't there, nor its thread.
    $ids = asCommenter($eve)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()->json('data.*.id');
    expect($ids)->toBe([$public]);
    asCommenter($eve)->getJson("/api/v1/social/title-comments/{$private}")->assertForbidden();
    asCommenter($eve)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Hop', 'parent_id' => $private])->assertForbidden();

    // Blocked: neither sees nor answers the other.
    MessageBlock::query()->create(['blocker_profile_id' => $max->id, 'blocked_profile_id' => $eve->id]);
    expect(asCommenter($eve)->getJson('/api/v1/social/titles/movie/550/comments')->json('data'))->toBe([]);
    asCommenter($eve)->putJson("/api/v1/social/title-comments/{$public}/like")->assertNotFound();

    // Hidden by the moderation.
    TitleComment::query()->whereKey($public)->update(['hidden_at' => now()]);
    asCommenter($lea)->getJson("/api/v1/social/title-comments/{$public}")->assertNotFound();

    // An answer on another title than its comment's.
    asCommenter($lea)->postJson('/api/v1/social/titles/tv/1399/comments', ['body' => 'Hop', 'parent_id' => $private])->assertNotFound();
});

it('reports a comment on a title to the moderation, which hides it', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $comment = commentOn($lea, 'Spoiler sans prévenir.');

    asCommenter($max)->postJson('/api/v1/social/reports', ['type' => 'title_comment', 'id' => $comment, 'reason' => 'spoiler'])
        ->assertCreated();
    $report = Report::query()->sole();
    expect($report->author_profile_id)->toBe($lea->id);

    $this->artisan('vixeo:moderate', ['report' => $report->id, 'action' => 'hide', '--reason' => 'Spoiler non signalé.'])->assertSuccessful();
    expect(TitleComment::query()->find($comment)->hidden_at)->not->toBeNull();
    asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()->assertJsonCount(0, 'data');
});

it('needs a username to comment, and checks the text', function () {
    $nobody = commenter('placeholder');
    $nobody->forceFill(['username' => null])->save();

    asCommenter($nobody)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Coucou'])->assertForbidden();

    $lea = commenter('lea');
    asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => '   '])->assertUnprocessable()
        ->assertJsonValidationErrors('body');
    asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => str_repeat('a', 501)])->assertUnprocessable();
    asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Ok', 'parent_id' => 999])->assertNotFound();
});
