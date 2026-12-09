<?php

use App\Models\MessageBlock;
use App\Models\Profile;
use App\Models\Report;
use App\Models\SocialNotification;
use App\Models\TitleComment;
use App\Models\TmdbRating;
use App\Models\User;
use App\Services\Social\SocialNotifications;
use App\Services\Social\TitleComments;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
        // GIPHY (docs/social.md): a search, the trending GIFs, a GIF by its id.
        if (str_starts_with($request->url(), 'https://api.giphy.com/v1/gifs/search')) {
            return Http::response(['data' => [giphyGif('swing1'), giphyGif('swing2')], 'pagination' => ['total_count' => 60]]);
        }
        if (str_starts_with($request->url(), 'https://api.giphy.com/v1/gifs/trending')) {
            return Http::response(['data' => [giphyGif('trend1')], 'pagination' => ['total_count' => 1]]);
        }
        if (preg_match('#^https://api\.giphy\.com/v1/gifs/([A-Za-z0-9]+)\?#', $request->url(), $m) === 1) {
            return $m[1] === 'unknown' ? Http::response(['data' => [], 'meta' => ['status' => 404]], 404) : Http::response(['data' => giphyGif($m[1])]);
        }
        // DeepL: English becomes French, French stays.
        if (str_contains($request->url(), 'deepl.com/v2/translate')) {
            $text = $request->data()['text'][0];

            return Http::response(['translations' => [str_starts_with($text, 'I ')
                ? ['detected_source_language' => 'EN', 'text' => 'Je ne comprends pas.']
                : ['detected_source_language' => 'FR', 'text' => $text]]]);
        }

        return Http::response(['results' => []]);
    });
});

/** A GIF as GIPHY gives it. */
function giphyGif(string $id): array
{
    return [
        'id' => $id,
        'title' => 'Swing GIF',
        'images' => [
            'original' => [
                'url' => "https://media1.giphy.com/media/{$id}/giphy.gif",
                'width' => '480',
                'height' => '270',
                'webp' => "https://media1.giphy.com/media/{$id}/giphy.webp",
                'webp_size' => '800000',
            ],
            'fixed_width' => ['url' => "https://media1.giphy.com/media/{$id}/200w.gif", 'webp' => "https://media1.giphy.com/media/{$id}/200w.webp"],
            'downsized_medium' => ['url' => "https://media1.giphy.com/media/{$id}/giphy-downsized-medium.gif"],
        ],
    ];
}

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

it('notifies the members mentioned in a comment, once each, if they may see it', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $zoe = commenter('Zoe');
    $blocker = commenter('bloque');
    MessageBlock::query()->create(['blocker_profile_id' => $blocker->id, 'blocked_profile_id' => $max->id]);

    expect(TitleComments::mentions('Vu avec @lea et @Zoe, @lea encore, pas lea@mail.fr ni @ab'))
        ->toBe(['lea', 'zoe']);

    $first = commentOn($lea, 'Chef-d’œuvre.');
    // @lea already gets « réponse »; @zoe (any case) a mention; @max is the author; the profile
    // that blocked him gets nothing; @inconnu doesn't exist.
    $reply = commentOn($max, 'Vu avec @lea, @zoe, @max, @bloque et @inconnu !', $first);

    expect(SocialNotification::query()->where('profile_id', $lea->id)->pluck('type')->all())
        ->toBe([SocialNotification::TITLE_COMMENT_REPLY]);
    $mention = SocialNotification::query()->where('profile_id', $zoe->id)->sole();
    expect($mention->type)->toBe(SocialNotification::TITLE_COMMENT_MENTION)
        ->and($mention->title_comment_id)->toBe($reply)
        ->and(SocialNotification::query()->whereIn('profile_id', [$max->id, $blocker->id])->count())->toBe(0);

    $message = SocialNotifications::message($mention->load(['actor', 'titleComment']));
    expect($message->title)->toBe('Mention')
        ->and($message->body)->toContain('(@max) vous a mentionné dans un commentaire sur Fight Club')
        ->and($message->path)->toBe("/comments/{$reply}");
    asCommenter($zoe)->getJson('/api/v1/notifications')->assertOk()
        ->assertJsonPath('data.0.type', 'title_comment_mention')->assertJsonPath('data.0.title_comment.id', $reply);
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

it('rates a title in a comment, then filters and sorts the comments by their rating (« Commentaires et avis »)', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $eve = commenter('eve');
    $rate = fn (Profile $p, string $body, ?float $rating) => (int) asCommenter($p)->postJson(
        '/api/v1/social/titles/movie/550/comments', array_filter(['body' => $body, 'rating' => $rating], fn ($v) => $v !== null),
    )->assertCreated()->json('data.id');
    $good = $rate($lea, 'Chef-d’œuvre', 9);
    $bad = $rate($max, 'Bof', 4);
    $plain = $rate($eve, 'Quelqu’un l’a vu au cinéma ?', null);

    // The rating is the author's review too, which marks the movie watched.
    expect(TmdbRating::query()->where('profile_id', $lea->id)->where('target', 'movie/550')->value('value'))->toEqual(9.0)
        ->and($lea->items()->where('item_id', 'movie:550')->value('is_watched'))->toBeTruthy();

    $all = asCommenter($eve)->getJson('/api/v1/social/titles/movie/550/comments?sort=recent')->assertOk();
    expect(collect($all->json('data'))->pluck('id')->all())->toBe([$plain, $bad, $good])
        ->and($all->json('data.2.rating'))->toEqual(9)
        ->and($all->json('data.0.rating'))->toBeNull();
    $with = asCommenter($eve)->getJson('/api/v1/social/titles/movie/550/comments?reviews=with&sort=rating')->assertOk();
    expect(collect($with->json('data'))->pluck('id')->all())->toBe([$good, $bad]);
    asCommenter($eve)->getJson('/api/v1/social/titles/movie/550/comments?reviews=with&sort=rating_asc')->assertOk()
        ->assertJsonPath('data.0.id', $bad);
    asCommenter($eve)->getJson('/api/v1/social/titles/movie/550/comments?reviews=with&min_rating=6')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $good);
    asCommenter($eve)->getJson('/api/v1/social/titles/movie/550/comments?reviews=without')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $plain);

    // Lea's reviews on her page: her rated comments, the most recent first.
    asCommenter($lea)->postJson('/api/v1/social/titles/tv/1399/comments', ['body' => 'Culte', 'rating' => 10])->assertCreated();
    $mine = asCommenter($max)->getJson('/api/v1/social/profiles/lea/title-reviews')->assertOk();
    expect(collect($mine->json('data'))->pluck('rating')->all())->toEqual([10, 9])
        ->and($mine->json('data.1.title.id'))->toBe(550);
    asCommenter($max)->getJson('/api/v1/social/profiles/lea')->assertOk()->assertJsonPath('data.title_reviews_count', 2);

    // A rating alone is a review too.
    asCommenter($eve)->postJson('/api/v1/social/titles/tv/1399/comments', ['rating' => 8])->assertCreated()
        ->assertJsonPath('data.body', '')->assertJsonPath('data.rating', 8);

    // Not on a reply, by half points, 0.5 to 10.
    asCommenter($max)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Oui', 'parent_id' => $plain, 'rating' => 8])
        ->assertUnprocessable()->assertJsonValidationErrors('rating');
    asCommenter($max)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Hmm', 'rating' => 7.3])
        ->assertUnprocessable()->assertJsonValidationErrors('rating');
    asCommenter($max)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Hmm', 'rating' => 11])
        ->assertUnprocessable()->assertJsonValidationErrors('rating');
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

describe('as in Bingers', function () {
    beforeEach(function () {
        Storage::fake('local');
        config(['services.giphy.key' => 'giphy-key', 'services.deepl.key' => 'deepl-key:fx']);
    });

    it('adds a photo to a comment: its shape kept, smaller, served publicly, deleted with it', function () {
        $lea = commenter('lea');
        $photo = UploadedFile::fake()->image('plage.jpg', 2400, 1200);

        $card = asCommenter($lea)->post('/api/v1/social/titles/movie/550/comments', ['photo' => $photo, 'contains_spoilers' => '0'], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        expect($card['body'])->toBe('')
            ->and($card['attachment'])->toMatchArray(['kind' => 'photo', 'width' => 1600, 'height' => 800])
            ->and($card['share_url'])->toBe(config('vixeo.app_url').'/comments/'.$card['id']);
        $files = Storage::disk('local')->files('comment-photos');
        expect($files)->toHaveCount(1);

        // Public, like a profile photo.
        $this->app['auth']->forgetGuards();
        $this->get(parse_url($card['attachment']['url'], PHP_URL_PATH))->assertOk()->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

        asCommenter($lea)->deleteJson("/api/v1/social/title-comments/{$card['id']}")->assertNoContent();
        expect(Storage::disk('local')->files('comment-photos'))->toBe([]);
    });

    it('searches GIFs through the API and keeps the one chosen, never an address sent by the app', function () {
        $lea = commenter('lea');

        asCommenter($lea)->getJson('/api/v1/social/gifs?q=balançoire')->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('meta', ['page' => 1, 'has_more' => true])
            ->assertJsonPath('data.0', [
                'id' => 'swing1',
                'title' => 'Swing GIF',
                'url' => 'https://media1.giphy.com/media/swing1/giphy.webp',
                'preview_url' => 'https://media1.giphy.com/media/swing1/200w.webp',
                'width' => 480,
                'height' => 270,
            ]);
        asCommenter($lea)->getJson('/api/v1/social/gifs')->assertOk()->assertJsonPath('data.0.id', 'trend1');

        $card = asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Moi devant la fin', 'gif_id' => 'swing2'])
            ->assertCreated()->json('data');
        expect($card['attachment'])->toBe(['kind' => 'gif', 'url' => 'https://media1.giphy.com/media/swing2/giphy.webp', 'width' => 480, 'height' => 270]);
        expect(TitleComment::query()->find($card['id'])->attachment['giphy_id'])->toBe('swing2');
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.giphy.com/v1/gifs/swing2?')
            && $request->data()['api_key'] === 'giphy-key' && $request->data()['rating'] === 'pg-13');

        asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['gif_id' => 'unknown'])
            ->assertUnprocessable()->assertJsonPath('errors.gif_id.0', 'Ce GIF est introuvable.');
        asCommenter($lea)->post('/api/v1/social/titles/movie/550/comments', ['gif_id' => 'swing1', 'photo' => UploadedFile::fake()->image('a.png', 64, 64)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('errors.photo.0', 'Ajoutez une photo ou un GIF, pas les deux.');
        asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => ''])
            ->assertUnprocessable()->assertJsonPath('errors.body.0', 'Écrivez un commentaire, ou ajoutez une note, une photo ou un GIF.');

        // Without a key: no GIFs.
        config(['services.giphy.key' => '']);
        asCommenter($lea)->getJson('/api/v1/social/gifs?q=chat')->assertOk()->assertJsonPath('available', false)->assertJsonPath('data', []);
        asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['gif_id' => 'swing1'])
            ->assertUnprocessable()->assertJsonPath('errors.gif_id.0', 'Les GIF ne sont pas encore disponibles.');
    });

    it('translates a comment written in another language into French, once', function () {
        $lea = commenter('lea');
        $max = commenter('max');
        $english = commentOn($lea, 'I do not understand.');
        $french = commentOn($max, 'Je ne comprends pas non plus.');

        $cards = collect(asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments?sort=recent')->assertOk()->json('data'))->keyBy('id');
        expect($cards[$english])->toMatchArray(['body' => 'I do not understand.', 'language' => 'en', 'translation' => 'Je ne comprends pas.'])
            ->and($cards[$french])->toMatchArray(['language' => null, 'translation' => null])
            ->and(TitleComment::query()->find($french)->language)->toBe('fr');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api-free.deepl.com/v2/translate'
            && $request->header('Authorization')[0] === 'DeepL-Auth-Key deepl-key:fx' && $request->data()['target_lang'] === 'FR');

        // A GIF alone isn't sent to DeepL.
        Http::fake();
        asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['gif_id' => 'swing1']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'deepl.com'));
    });

    it('shows « Abonnements »: the comments of the profiles followed, and mine', function () {
        $lea = commenter('lea');
        $max = commenter('max');
        $eve = commenter('eve');
        asCommenter($lea)->postJson('/api/v1/social/profiles/max/follow')->assertSuccessful();
        $mine = commentOn($lea, 'Le mien.');
        $followed = commentOn($max, 'Celui de Max.');
        commentOn($eve, 'Celui d’Ève.');

        $ids = asCommenter($lea)->getJson('/api/v1/social/titles/movie/550/comments?filter=following&sort=recent')->assertOk()->json('data.*.id');
        expect($ids)->toBe([$followed, $mine])
            ->and(asCommenter($lea)->getJson('/api/v1/social/titles/movie/550/comments')->json('meta.total'))->toBe(3);
    });

    it('hides a comment for the one who asks only (« Masquer le commentaire »)', function () {
        $lea = commenter('lea');
        $max = commenter('max');
        $comment = commentOn($max, 'Bof.');

        asCommenter($lea)->putJson("/api/v1/social/title-comments/{$comment}/hide")->assertNoContent();
        asCommenter($lea)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()->assertJsonCount(0, 'data');
        asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()->assertJsonCount(1, 'data');

        asCommenter($lea)->deleteJson("/api/v1/social/title-comments/{$comment}/hide")->assertNoContent();
        asCommenter($lea)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()->assertJsonCount(1, 'data');
    });

    it('comments a review like a title: replies, J\'aime, photos, the review in the thread', function () {
        $lea = commenter('lea');
        $max = commenter('max');
        $review = asCommenter($lea)->putJson("/api/v1/profiles/{$lea->id}/tmdb/ratings/movie/550", ['value' => 8, 'comment' => 'Culte.'])
            ->assertOk()->json('data.review_id');

        $card = asCommenter($max)->post("/api/v1/social/reviews/{$review}/comments", ['body' => 'Tout à fait', 'photo' => UploadedFile::fake()->image('p.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        expect($card)->toMatchArray(['review_id' => $review, 'can_delete' => true, 'is_mine' => true]);
        $reply = (int) asCommenter($lea)->postJson("/api/v1/social/reviews/{$review}/comments", ['body' => 'Merci', 'parent_id' => $card['id']])
            ->assertCreated()->json('data.id');
        // A reply belongs to the same review.
        asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Hop', 'parent_id' => $card['id']])->assertNotFound();

        $notifications = SocialNotification::query()->orderBy('id')->get(['profile_id', 'type', 'title_comment_id'])->toArray();
        expect($notifications)->toBe([
            ['profile_id' => $lea->id, 'type' => 'review_comment', 'title_comment_id' => $card['id']],
            ['profile_id' => $max->id, 'type' => 'title_comment_reply', 'title_comment_id' => $reply],
        ]);
        asCommenter($lea)->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('data.0.title_comment.review_id', $review)->assertJsonPath('data.0.title_comment.attachment', 'photo');

        $thread = asCommenter($max)->getJson("/api/v1/social/title-comments/{$reply}")->assertOk();
        expect($thread->json('review.id'))->toBe($review)
            ->and($thread->json('review.author.username'))->toBe('lea')
            ->and($thread->json('ancestors.0.id'))->toBe($card['id']);
        asCommenter($max)->getJson("/api/v1/social/reviews/{$review}")->assertOk()->assertJsonPath('data.comments_count', 2);

        // The review removed: its comments and their photos with it.
        asCommenter($lea)->deleteJson("/api/v1/profiles/{$lea->id}/tmdb/ratings/movie/550")->assertSuccessful();
        expect(TitleComment::query()->count())->toBe(0)
            ->and(Storage::disk('local')->files('comment-photos'))->toBe([]);
    });

    it('deletes the photos of an account\'s comments with the account', function () {
        $lea = commenter('lea');
        asCommenter($lea)->post('/api/v1/social/titles/movie/550/comments', ['photo' => UploadedFile::fake()->image('p.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertCreated();
        expect(Storage::disk('local')->files('comment-photos'))->toHaveCount(1);

        asCommenter($lea)->postJson('/api/v1/me/delete')->assertNoContent();
        expect(Storage::disk('local')->files('comment-photos'))->toBe([]);
    });
});

it('moves the comments of reviews written before into the comments of the review', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $review = asCommenter($lea)->putJson("/api/v1/profiles/{$lea->id}/tmdb/ratings/movie/550", ['value' => 8])->assertOk()->json('data.review_id');
    $old = DB::table('social_comments')->insertGetId([
        'profile_id' => $max->id, 'tmdb_rating_id' => $review, 'body' => 'Ancien commentaire', 'contains_spoilers' => true,
        'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
    ]);
    $notification = DB::table('social_notifications')->insertGetId([
        'profile_id' => $lea->id, 'actor_profile_id' => $max->id, 'type' => 'review_comment', 'tmdb_rating_id' => $review,
        'social_comment_id' => $old, 'created_at' => now(),
    ]);

    (require database_path('migrations/2026_12_01_160000_extend_title_comments.php'))->up();

    $moved = TitleComment::query()->sole();
    expect($moved->only(['profile_id', 'media_type', 'tmdb_id', 'tmdb_rating_id', 'body', 'contains_spoilers', 'title']))->toBe([
        'profile_id' => $max->id, 'media_type' => 'movie', 'tmdb_id' => 550, 'tmdb_rating_id' => $review,
        'body' => 'Ancien commentaire', 'contains_spoilers' => true, 'title' => 'Fight Club',
    ])->and(DB::table('social_comments')->count())->toBe(0)
        ->and(DB::table('social_notifications')->where('id', $notification)->value('title_comment_id'))->toBe($moved->id);
});

it('moves the former reviews of movies and shows to rated comments, once', function () {
    $lea = commenter('lea');
    $row = fn (string $type, int $id, ?string $comment, float $value) => DB::table('tmdb_ratings')->insert([
        'profile_id' => $lea->id, 'target' => "{$type}/{$id}", 'type' => $type, 'tmdb_id' => $id,
        'value' => $value, 'comment' => $comment, 'title' => "Titre {$id}", 'rated_at' => '2026-11-20 20:00:00',
        'created_at' => now(), 'updated_at' => now(),
    ] + (str_starts_with($type, 'episode') ? ['season_number' => 1, 'episode_number' => 2] : []));
    $row('movie', 550, 'Culte.', 9);
    $row('tv', 1399, null, 7);
    $row('episode', 1399, 'Quel épisode', 8);

    $migration = require database_path('migrations/2026_12_09_000001_move_reviews_to_title_comments.php');
    $migration->up();
    $migration->up();

    $moved = TitleComment::query()->where('profile_id', $lea->id)->orderBy('tmdb_id')->get();
    expect($moved)->toHaveCount(2)
        ->and($moved[0]->body)->toBe('Culte.')
        ->and($moved[0]->rating)->toEqual(9.0)
        ->and($moved[1]->body)->toBe('')
        ->and($moved[1]->created_at->toDateTimeString())->toBe('2026-11-20 20:00:00');
});

it('counts the views of a comment: shown to others, not to its author', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $id = commentOn($lea, 'Vu hier');

    asCommenter($lea)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()->assertJsonPath('data.0.views_count', 0);
    asCommenter($max)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()->assertJsonPath('data.0.views_count', 1);
    asCommenter($max)->getJson("/api/v1/social/title-comments/{$id}")->assertOk()->assertJsonPath('data.views_count', 2);
    expect(TitleComment::query()->find($id)->views_count)->toBe(2);
});

it('keeps one review per member and title, edited rather than written again', function () {
    $lea = commenter('lea');
    $id = (int) asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Bien', 'rating' => 6])
        ->assertCreated()->json('data.id');
    asCommenter($lea)->getJson('/api/v1/social/titles/movie/550/my-review')->assertOk()->assertJsonPath('data.id', $id);
    asCommenter($lea)->getJson('/api/v1/social/titles/tv/1399/my-review')->assertOk()->assertJsonPath('data', null);

    // A second review is refused; a comment without a rating is fine.
    asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Encore', 'rating' => 8])->assertUnprocessable();
    asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Quelqu’un l’a vu ?'])->assertCreated();

    // Edited: its text and rating, its review's rating too.
    asCommenter($lea)->putJson("/api/v1/social/title-comments/{$id}", ['body' => 'Revu : excellent', 'rating' => 9])->assertOk()
        ->assertJsonPath('data.body', 'Revu : excellent')->assertJsonPath('data.rating', 9);
    expect(TmdbRating::query()->where('profile_id', $lea->id)->where('target', 'movie/550')->value('value'))->toEqual(9.0);

    // Only by its author.
    asCommenter(commenter('max'))->putJson("/api/v1/social/title-comments/{$id}", ['body' => 'Non', 'rating' => null])->assertForbidden();
});

it('keeps only the latest of several reviews of the same title', function () {
    $lea = commenter('lea');
    $old = TitleComment::query()->create(['profile_id' => $lea->id, 'media_type' => 'movie', 'tmdb_id' => 550, 'body' => '', 'rating' => 6]);
    $kept = TitleComment::query()->create(['profile_id' => $lea->id, 'media_type' => 'movie', 'tmdb_id' => 550, 'body' => 'Revu', 'rating' => 8]);

    (require database_path('migrations/2026_12_09_000003_keep_one_review_per_title.php'))->up();

    expect(TitleComment::query()->find($old->id))->toBeNull()
        ->and(TitleComment::query()->find($kept->id)->rating)->toEqual(8.0);
});

it('filters and sorts a member\'s reviews: type, genre, rating, year; comments, likes, views', function () {
    $lea = commenter('lea');
    $max = commenter('max');
    $movie = (int) asCommenter($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Film', 'rating' => 6])->assertCreated()->json('data.id');
    $show = (int) asCommenter($lea)->postJson('/api/v1/social/titles/tv/1399/comments', ['body' => 'Série', 'rating' => 9])->assertCreated()->json('data.id');
    asCommenter($max)->putJson("/api/v1/social/title-comments/{$movie}/like")->assertOk();
    $url = '/api/v1/social/profiles/lea/title-reviews';

    $all = asCommenter($max)->getJson($url)->assertOk();
    expect(collect($all->json('data'))->pluck('id')->all())->toBe([$show, $movie])
        ->and($all->json('meta.genres'))->not->toBeEmpty()
        ->and($all->json('data.1.likes_count'))->toBe(1);
    expect(TitleComment::query()->find($movie)->title_year)->not->toBeNull();

    expect(asCommenter($max)->getJson("{$url}?type=movie")->json('data.0.id'))->toBe($movie);
    expect(asCommenter($max)->getJson("{$url}?min_rating=8")->json('data'))->toHaveCount(1);
    expect(asCommenter($max)->getJson("{$url}?year_from=2190")->json('data'))->toBe([]);
    expect(asCommenter($max)->getJson("{$url}?sort=rating_asc")->json('data.0.id'))->toBe($movie);
    expect(asCommenter($max)->getJson("{$url}?sort=likes")->json('data.0.id'))->toBe($movie);
    $genre = $all->json('meta.genres.0');
    expect(asCommenter($max)->getJson("{$url}?genre=".urlencode($genre))->json('data'))->not->toBeEmpty();
    expect(asCommenter($max)->getJson("{$url}?genre=Inexistant")->json('data'))->toBe([]);
    asCommenter($max)->getJson("{$url}?sort=nope")->assertUnprocessable();
});
