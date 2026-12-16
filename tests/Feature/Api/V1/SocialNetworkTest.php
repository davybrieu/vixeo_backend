<?php

use App\Enums\ItemType;
use App\Models\DiaryEntry;
use App\Models\Profile;
use App\Models\ProfileItem;
use App\Models\ProfileList;
use App\Models\Report;
use App\Models\SocialActivity;
use App\Models\SocialNotification;
use App\Models\TmdbRating;
use App\Models\User;
use App\Services\Accounts;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\V1\Catalog\TmdbFixtures as Tmdb;

/*
 * The social network of movies and TV shows (docs/social.md, docs/moderation.md): lists, comments,
 * spoilers, viewings, feed, activity, the social part of a title page, tastes in common, blocks,
 * reports, titles sent in a message and the profile's settings.
 */

beforeEach(function () {
    config([
        'services.tmdb.token' => 'test-token',
        'services.tmdb.api_key' => null,
        'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
    ]);
    Http::preventStrayRequests();
    // Any movie or TV show: « Film 550 »… (Fight Club and Game of Thrones for 550 and 1399).
    Http::fake(function (Request $request) {
        if (preg_match('#/3/movie/(\d+)\?#', $request->url(), $m) === 1) {
            $id = (int) $m[1];

            return Http::response(['id' => $id, 'title' => $id === 550 ? 'Fight Club' : "Film {$id}", 'poster_path' => "/p{$id}.jpg"] + Tmdb::movieDetails());
        }
        if (preg_match('#/3/tv/(\d+)\?#', $request->url(), $m) === 1) {
            return Http::response(['id' => (int) $m[1]] + Tmdb::showDetails());
        }

        return Http::response(['results' => []]);
    });
});

function socialMember(string $username, array $attributes = []): Profile
{
    return Profile::factory()->for(User::factory())->create(['username' => $username, ...$attributes]);
}

/** Acts as the account that owns [profile]. */
function as_(Profile $profile): mixed
{
    Sanctum::actingAs($profile->user);

    return test();
}

function follows(Profile $follower, Profile $followed): void
{
    DB::table('profile_follows')->insert([
        'follower_profile_id' => $follower->id, 'followed_profile_id' => $followed->id,
        'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function socialReview(Profile $author, int $movie, float $value, ?string $comment = null, array $attributes = []): TmdbRating
{
    return TmdbRating::forceCreate($attributes + [
        'profile_id' => $author->id, 'target' => "movie/{$movie}", 'type' => 'movie', 'tmdb_id' => $movie,
        'value' => $value, 'comment' => $comment, 'title' => "Film {$movie}", 'rated_at' => now(),
    ]);
}

/** Marks a movie watched by the synchronisation, as the player and the « Vu » button do. */
function watch(Profile $profile, int $movie, string $at = '2026-11-20T20:00:00Z'): void
{
    as_($profile)->postJson("/api/v1/profiles/{$profile->id}/sync", ['changes' => [[
        'source' => 'tmdb', 'item_id' => "movie:{$movie}", 'type' => 'movie', 'title' => "Film {$movie}",
        'watched' => ['value' => true, 'at' => $at],
    ]]])->assertOk();
}

/** Likes (« J'aime ») a movie, or no longer, through the synchronisation. */
function like(Profile $profile, int $movie, bool $value = true, ?string $at = null): void
{
    as_($profile)->postJson("/api/v1/profiles/{$profile->id}/sync", ['changes' => [[
        'source' => 'tmdb', 'item_id' => "movie:{$movie}", 'type' => 'movie', 'title' => "Film {$movie}",
        'poster_url' => "https://image.tmdb.org/t/p/w342/p{$movie}.jpg",
        'liked' => ['value' => $value, 'at' => $at ?? now()->toIso8601String()],
    ]]])->assertOk();
}

describe('lists', function () {
    it('gives the trending lists: the most liked lately, never mine, muted ones nor short ones', function () {
        [$me, $lea, $max, $zoe] = [socialMember('me'), socialMember('lea'), socialMember('max'), socialMember('zoe')];
        $items = ['movie:550', 'movie:551', 'movie:552'];
        $quiet = (int) as_($lea)->postJson('/api/v1/social/lists', ['title' => 'Calme', 'items' => $items])->json('data.id');
        $loved = (int) as_($max)->postJson('/api/v1/social/lists', ['title' => 'Adorée', 'items' => $items])->json('data.id');
        as_($max)->postJson('/api/v1/social/lists', ['title' => 'Courte', 'items' => ['movie:550']])->assertCreated();
        as_($me)->postJson('/api/v1/social/lists', ['title' => 'La mienne', 'items' => $items])->assertCreated();
        $muted = (int) as_($zoe)->postJson('/api/v1/social/lists', ['title' => 'Masquée', 'items' => $items])->json('data.id');
        as_($lea)->putJson("/api/v1/social/lists/{$loved}/like")->assertOk();
        as_($zoe)->putJson("/api/v1/social/lists/{$loved}/like")->assertOk();
        as_($me)->postJson('/api/v1/social/profiles/zoe/mute')->assertOk();

        $response = as_($me)->getJson('/api/v1/social/lists/trending')->assertOk();
        expect(array_column($response->json('data'), 'id'))->toBe([$loved, $quiet])
            ->and($response->json('meta.total'))->toBe(2)
            ->and($muted)->toBeGreaterThan(0);
    });

    it('gives the stories of the accounts followed: those who did something this week', function () {
        [$me, $lea, $max, $zoe] = [socialMember('me'), socialMember('lea'), socialMember('max'), socialMember('zoe')];
        follows($me, $lea);
        follows($me, $max);
        watch($lea, 550, now()->subDays(10)->toIso8601String());
        DB::table('social_activities')->where('profile_id', $lea->id)->update(['created_at' => now()->subDays(10)]);
        watch($max, 551);
        watch($max, 552);
        watch($zoe, 553);

        $stories = as_($me)->getJson('/api/v1/social/stories')->assertOk()->json('data');
        expect(array_column($stories, 'username'))->toBe(['max'])
            ->and($stories[0]['latest_activity_id'])->toBe((int) DB::table('social_activities')->where('profile_id', $max->id)->max('id'))
            ->and($stories[0]['latest_activity_at'])->toBeString();
    });

    it('sorts the lists: by title, number of titles, J\'aime (developer\'s request, 09/12/2026)', function () {
        $lea = socialMember('lea');
        $max = socialMember('max');
        $big = (int) as_($lea)->postJson('/api/v1/social/lists', ['title' => 'Zèbre', 'items' => ['movie:550', 'movie:551']])->assertCreated()->json('data.id');
        $small = (int) as_($lea)->postJson('/api/v1/social/lists', ['title' => 'Abeille', 'items' => ['movie:550']])->assertCreated()->json('data.id');
        as_($max)->putJson("/api/v1/social/lists/{$small}/like")->assertOk();

        $ids = fn (string $url) => collect(as_($lea)->getJson($url)->assertOk()->json('data'))->pluck('id')->all();
        expect($ids('/api/v1/social/lists?sort=title'))->toBe([$small, $big])
            ->and($ids('/api/v1/social/lists?sort=items'))->toBe([$big, $small])
            ->and($ids('/api/v1/social/lists?sort=oldest'))->toBe([$big, $small])
            ->and($ids('/api/v1/social/profiles/lea/lists?sort=likes'))->toBe([$small, $big]);
        as_($lea)->getJson('/api/v1/social/lists?sort=nope')->assertUnprocessable();
    });

    it('creates a list with its titles, in order, and caps it at 100', function () {
        $lea = socialMember('lea');

        $list = as_($lea)->postJson('/api/v1/social/lists', [
            'title' => 'Mon top 10 de 2026', 'description' => 'Dans l’ordre.', 'items' => ['movie:551', 'movie:550', 'tv:1399', 'movie:550'],
        ])->assertCreated()
            ->assertJsonMissingPath('data.kind')
            ->assertJsonPath('data.description', 'Dans l’ordre.')
            ->assertJsonPath('data.items_count', 3)
            ->assertJsonPath('data.items.*.item_id', ['movie:551', 'movie:550', 'tv:1399'])
            ->assertJsonPath('data.items.1.title', 'Fight Club')
            ->assertJsonPath('data.items.2.title', 'Game of Thrones')
            ->assertJsonPath('data.cover.0', 'https://image.tmdb.org/t/p/w342/p551.jpg')
            ->json('data');
        // In the feed once it has a title.
        expect(SocialActivity::query()->where('profile_list_id', $list['id'])->count())->toBe(1);

        as_($lea)->postJson('/api/v1/social/lists', ['title' => 'Trop', 'items' => array_map(fn ($i) => "movie:{$i}", range(1, 101))])
            ->assertUnprocessable()->assertJsonValidationErrors('items');

        // Reordered, then a title added at the end and one removed.
        as_($lea)->putJson("/api/v1/social/lists/{$list['id']}", ['title' => 'Mon top', 'items' => ['tv:1399', 'movie:551']])
            ->assertOk()->assertJsonPath('data.items.*.item_id', ['tv:1399', 'movie:551'])->assertJsonPath('data.title', 'Mon top');
        as_($lea)->postJson("/api/v1/social/lists/{$list['id']}/items", ['item' => 'movie:552'])
            ->assertOk()->assertJsonPath('data.items.*.item_id', ['tv:1399', 'movie:551', 'movie:552']);
        as_($lea)->deleteJson("/api/v1/social/lists/{$list['id']}/items/movie/551")
            ->assertOk()->assertJsonPath('data.items.*.position', [0, 1])->assertJsonPath('data.items_count', 2);

        // « Ajouter à une liste »: which lists have a title.
        as_($lea)->getJson('/api/v1/social/lists?item=movie:552')->assertOk()->assertJsonPath('data.0.contains', true);
        as_($lea)->getJson('/api/v1/social/lists?item=movie:550')->assertOk()->assertJsonPath('data.0.contains', false);
    });

    it('has a banner, a type of titles, counts per type and « ajouts de tous » (developer\'s request, 15/12/2026)', function () {
        $lea = socialMember('lea');
        $max = socialMember('max');
        $zoe = socialMember('zoe');

        $list = as_($lea)->postJson('/api/v1/social/lists', [
            'title' => 'Séries', 'title_type' => 'tv', 'items' => ['tv:1399', 'movie:550'],
        ])->assertCreated()
            ->assertJsonPath('data.title_type', 'tv')
            ->assertJsonPath('data.open_to_all', false)
            ->assertJsonPath('data.banner_url', null)
            ->assertJsonPath('data.items.*.item_id', ['tv:1399'])
            ->assertJsonPath('data.shows_count', 1)
            ->assertJsonPath('data.movies_count', 0)
            ->assertJsonCount(1, 'data.backdrops')
            ->json('data');
        as_($lea)->postJson("/api/v1/social/lists/{$list['id']}/items", ['item' => 'movie:550'])
            ->assertUnprocessable()->assertJsonPath('message', 'Cette liste n’accepte que des séries.');

        // Not open: nobody else adds.
        as_($max)->postJson("/api/v1/social/lists/{$list['id']}/items", ['item' => 'tv:1400'])->assertForbidden();
        as_($max)->getJson("/api/v1/social/lists/{$list['id']}")->assertOk()->assertJsonPath('data.can_add', false);

        // A banner, both types, open to all.
        as_($lea)->putJson("/api/v1/social/lists/{$list['id']}", [
            'title' => 'Séries', 'title_type' => 'all', 'open_to_all' => true, 'banner' => 'movie:550',
        ])->assertOk()
            ->assertJsonPath('data.banner_item', 'movie:550')
            ->assertJsonPath('data.open_to_all', true)
            ->assertJsonPath('data.items.*.item_id', ['tv:1399']);
        expect(ProfileList::query()->find($list['id'])->banner_path)->not->toBeNull();

        $added = as_($max)->postJson("/api/v1/social/lists/{$list['id']}/items", ['item' => 'movie:551'])
            ->assertOk()->assertJsonPath('data.can_add', true)->json('data.items');
        expect(collect($added)->pluck('can_remove', 'item_id')->all())->toBe(['tv:1399' => false, 'movie:551' => true]);
        as_($max)->getJson('/api/v1/social/profiles/lea/lists')->assertOk()
            ->assertJsonPath('data.0.movies_count', 1)->assertJsonPath('data.0.shows_count', 1);

        // Max removes his title, not Léa's; Zoé removes nothing.
        as_($zoe)->deleteJson("/api/v1/social/lists/{$list['id']}/items/movie/551")->assertForbidden();
        as_($max)->deleteJson("/api/v1/social/lists/{$list['id']}/items/tv/1399")->assertForbidden();
        as_($max)->deleteJson("/api/v1/social/lists/{$list['id']}/items/movie/551")->assertOk()->assertJsonPath('data.items_count', 1);

        // Automatic again.
        as_($lea)->putJson("/api/v1/social/lists/{$list['id']}", ['title' => 'Séries', 'banner' => null])
            ->assertOk()->assertJsonPath('data.banner_url', null)->assertJsonPath('data.open_to_all', true);
        as_($lea)->putJson("/api/v1/social/lists/{$list['id']}", ['title' => 'Séries', 'title_type' => 'books'])
            ->assertUnprocessable()->assertJsonValidationErrors('title_type');
    });

    it('takes a banner from a title\'s images or imported from the device, and gives its link (developer\'s request, 15/12/2026)', function () {
        Storage::fake('local');
        $lea = socialMember('lea');
        $list = as_($lea)->postJson('/api/v1/social/lists', [
            'title' => 'Mes films', 'banner' => 'movie:550', 'banner_image' => '/autre-image.jpg',
        ])->assertCreated()
            ->assertJsonPath('data.banner_url', 'https://image.tmdb.org/t/p/w1280/autre-image.jpg')
            ->assertJsonPath('data.banner_imported', false)
            ->json('data');
        expect($list['share_url'])->toBe("https://vixeo.test/lists/{$list['id']}");
        as_($lea)->putJson("/api/v1/social/lists/{$list['id']}", ['title' => 'Mes films', 'banner' => 'movie:550', 'banner_image' => 'javascript:x'])
            ->assertUnprocessable()->assertJsonValidationErrors('banner_image');

        // Imported: replaces the title's image, served publicly.
        $url = as_($lea)->post("/api/v1/social/lists/{$list['id']}/banner", ['banner' => UploadedFile::fake()->image('b.jpg', 1800, 1000)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.banner_imported', true)->assertJsonPath('data.banner_item', null)
            ->json('data.banner_url');
        $this->get($url)->assertOk();
        $file = ProfileList::query()->find($list['id'])->banner_file;
        expect(Storage::disk('local')->exists("list-banners/{$file}"))->toBeTrue();

        // Not someone else's list.
        as_(socialMember('max'))->post("/api/v1/social/lists/{$list['id']}/banner", ['banner' => UploadedFile::fake()->image('b.jpg', 1800, 1000)], ['Accept' => 'application/json'])
            ->assertNotFound();

        // Removed: automatic again; deleting the list deletes the file.
        as_($lea)->deleteJson("/api/v1/social/lists/{$list['id']}/banner")->assertOk()->assertJsonPath('data.banner_url', null);
        expect(Storage::disk('local')->exists("list-banners/{$file}"))->toBeFalse();
        as_($lea)->post("/api/v1/social/lists/{$list['id']}/banner", ['banner' => UploadedFile::fake()->image('b.jpg', 1800, 1000)], ['Accept' => 'application/json'])->assertOk();
        $file = ProfileList::query()->find($list['id'])->banner_file;
        as_($lea)->deleteJson("/api/v1/social/lists/{$list['id']}")->assertNoContent();
        expect(Storage::disk('local')->exists("list-banners/{$file}"))->toBeFalse();
    });

    it('is seen by those who see the account, liked and commented', function () {
        $lea = socialMember('lea', ['is_private' => true]);
        $max = socialMember('max');
        $list = ProfileList::query()->create(['profile_id' => $lea->id, 'title' => 'Horreur', 'items_count' => 0]);

        as_($max)->getJson("/api/v1/social/lists/{$list->id}")->assertForbidden();
        as_($max)->putJson("/api/v1/social/lists/{$list->id}/like")->assertForbidden();
        follows($max, $lea);

        as_($max)->putJson("/api/v1/social/lists/{$list->id}/like")->assertOk()->assertJsonPath('likes_count', 1);
        as_($max)->postJson("/api/v1/social/lists/{$list->id}/comments", ['body' => '  Super liste !  '])
            ->assertCreated()->assertJsonPath('data.body', 'Super liste !')->assertJsonPath('data.can_delete', true);
        expect(SocialNotification::query()->where('profile_id', $lea->id)->pluck('type')->sort()->values()->all())
            ->toBe(['list_comment', 'list_like']);
        as_($max)->getJson("/api/v1/social/lists/{$list->id}")->assertOk()
            ->assertJsonPath('data.liked', true)->assertJsonPath('data.comments_count', 1)->assertJsonPath('data.is_mine', false);

        // Not one's own list; nobody else changes it.
        as_($lea)->putJson("/api/v1/social/lists/{$list->id}/like")->assertUnprocessable();
        as_($max)->putJson("/api/v1/social/lists/{$list->id}", ['title' => 'À moi'])->assertNotFound();
        as_($max)->getJson('/api/v1/social/profiles/lea/lists')->assertOk()->assertJsonCount(0, 'data');
    });
});

describe('reviews: spoilers and comments', function () {
    it('keeps the spoilers flag and lets the review be commented', function () {
        $lea = socialMember('lea');
        $max = socialMember('max');
        $id = as_($lea)->putJson("/api/v1/profiles/{$lea->id}/tmdb/ratings/movie/550", ['value' => 9, 'comment' => 'La fin !', 'contains_spoilers' => true])
            ->assertOk()->assertJsonPath('data.contains_spoilers', true)->json('data.review_id');

        $comment = as_($max)->postJson("/api/v1/social/reviews/{$id}/comments", ['body' => 'Pas d’accord', 'contains_spoilers' => true])
            ->assertCreated()->json('data');
        as_($max)->getJson("/api/v1/social/reviews/{$id}")->assertOk()
            ->assertJsonPath('data.author.username', 'lea')
            ->assertJsonPath('data.contains_spoilers', true)
            ->assertJsonPath('data.comments_count', 1);
        // The same comments as those of a title (pages of 20): the review's author may delete them.
        as_($max)->getJson("/api/v1/social/reviews/{$id}/comments")->assertOk()
            ->assertJsonPath('data.0.body', 'Pas d’accord')->assertJsonPath('data.0.contains_spoilers', true)
            ->assertJsonPath('data.0.review_id', $id)->assertJsonPath('data.0.can_delete', true)
            ->assertJsonPath('meta.total', 1);
        as_($lea)->getJson("/api/v1/social/reviews/{$id}/comments")->assertOk()->assertJsonPath('data.0.can_delete', true);
        expect(SocialNotification::query()->where('profile_id', $lea->id)->value('type'))->toBe('review_comment');
        // Not with the comments of the title itself.
        as_($max)->getJson('/api/v1/social/titles/movie/550/comments')->assertOk()->assertJsonCount(0, 'data');

        // Deleted by the author of the review; a third profile can't.
        $zoe = socialMember('zoe');
        as_($zoe)->deleteJson("/api/v1/social/title-comments/{$comment['id']}")->assertForbidden();
        as_($lea)->deleteJson("/api/v1/social/title-comments/{$comment['id']}")->assertNoContent();
        as_($max)->getJson("/api/v1/social/reviews/{$id}/comments")->assertOk()->assertJsonCount(0, 'data');
    });
});

describe('viewings', function () {
    it('logs a title that becomes watched, then another viewing, and counts the year', function () {
        $lea = socialMember('lea');
        watch($lea, 550, '2026-03-10T20:00:00Z');
        watch($lea, 550, '2026-03-10T20:00:00Z');

        $entry = DiaryEntry::query()->sole();
        expect($entry->title)->toBe('Fight Club')->and($entry->runtime)->toBe(139)->and($entry->rewatch)->toBeFalse()
            ->and($entry->genres)->toBe(['Drame']);

        as_($lea)->postJson("/api/v1/profiles/{$lea->id}/diary", ['item' => 'movie:550', 'watched_at' => '2026-06-01T21:00:00Z'])
            ->assertCreated()->assertJsonPath('data.rewatch', true)->assertJsonPath('data.item_id', 'movie:550');
        socialReview($lea, 550, 8.5);

        expect(DiaryEntry::query()->count())->toBe(2);
        // No « Bilan de l'année » any more (developer's request, 07/12/2026): the « Statistiques ».
        as_($lea)->getJson('/api/v1/social/profiles/lea/stats?year=2026')->assertNotFound();
        as_($lea)->getJson('/api/v1/social/profiles/lea/statistics?year=2026')->assertOk()
            ->assertJsonPath('data.figures.movies', 1)
            ->assertJsonPath('data.figures.rewatches', 1);

        // No « Journal » any more: neither read nor deleted by the app.
        as_($lea)->getJson('/api/v1/social/profiles/lea/diary')->assertNotFound();
        as_($lea)->deleteJson("/api/v1/profiles/{$lea->id}/diary/{$entry->id}")->assertNotFound();
    });
});

describe('the feed', function () {
    it('shows a review written as a comment on the title, with its text (16/12/2026)', function () {
        [$me, $lea] = [socialMember('me'), socialMember('lea')];
        follows($me, $lea);
        $comment = (int) as_($lea)->postJson('/api/v1/social/titles/movie/700/comments', ['body' => 'Une claque', 'rating' => 9, 'contains_spoilers' => true])
            ->assertCreated()->json('data.id');

        $feed = as_($me)->getJson('/api/v1/social/feed')->assertOk()->json('data');
        expect(array_column($feed, 'kind'))->toBe(['review'])
            ->and($feed[0]['review'])->toMatchArray(['comment' => 'Une claque', 'title_comment_id' => $comment, 'contains_spoilers' => true]);
        expect(as_($me)->getJson('/api/v1/social/feed/for-you')->assertOk()->json('data.0.review.title_comment_id'))->toBe($comment);
    });

    it('shows what the followed profiles did, groups the watched titles and leaves out the muted ones', function () {
        [$me, $lea, $max, $zoe] = [socialMember('me'), socialMember('lea'), socialMember('max'), socialMember('zoe')];
        follows($me, $lea);
        follows($me, $max);
        watch($lea, 600);
        watch($max, 600);
        watch($zoe, 600);
        // Lea also reviewed what she watched: the review only.
        watch($lea, 700);
        as_($lea)->putJson("/api/v1/profiles/{$lea->id}/tmdb/ratings/movie/700", ['value' => 7, 'comment' => 'Bien'])->assertOk();
        as_($me)->postJson('/api/v1/social/lists', ['title' => 'Cultes', 'items' => ['movie:550']])->assertCreated();
        // Likes (« J'aime »), grouped by title like the watched ones.
        like($lea, 800);
        like($max, 800);
        like($zoe, 800);

        $feed = as_($me)->getJson('/api/v1/social/feed')->assertOk()->json();
        expect(array_column($feed['data'], 'kind'))->toBe(['liked', 'list', 'review', 'watched'])
            ->and($feed['data'][0]['title'])->toMatchArray(['item_id' => 'movie:800', 'type' => 'movie', 'id' => 800, 'title' => 'Film 800'])
            ->and($feed['data'][0]['title']['poster_url'])->toBe('https://image.tmdb.org/t/p/w342/p800.jpg')
            ->and(array_column($feed['data'][0]['profiles'], 'username'))->toBe(['max', 'lea'])
            ->and($feed['data'][0]['profiles_count'])->toBe(2)
            ->and($feed['data'][2]['review']['author']['username'])->toBe('lea')
            ->and($feed['data'][3]['title']['item_id'])->toBe('movie:600')
            ->and($feed['data'][3]['profiles_count'])->toBe(2)
            ->and($feed['next'])->toBeNull();

        // Unliked: no longer in the feed.
        like($max, 800, false);
        expect(as_($me)->getJson('/api/v1/social/feed')->json('data.0.profiles_count'))->toBe(1);

        as_($me)->postJson('/api/v1/social/profiles/lea/mute')->assertOk();
        $kinds = array_column(as_($me)->getJson('/api/v1/social/feed')->json('data'), 'kind');
        expect($kinds)->toBe(['list', 'watched']);
    });

    it('lists a member\'s activity, each action with its date', function () {
        [$me, $lea] = [socialMember('me'), socialMember('lea')];
        $this->travelTo('2026-11-20 20:00:00');
        watch($lea, 600, '2026-11-20T20:00:00Z');
        $this->travelTo('2026-11-21 10:00:00');
        like($lea, 600);
        $this->travelTo('2026-11-22 18:30:00');
        as_($lea)->putJson("/api/v1/profiles/{$lea->id}/tmdb/ratings/movie/600", ['value' => 8, 'comment' => 'Bien'])->assertOk();
        as_($lea)->postJson('/api/v1/social/lists', ['title' => 'Top 10', 'items' => ['movie:600']])->assertCreated();
        // Episodes of the same show the same day: together.
        foreach ([1, 2] as $episode) {
            as_($lea)->postJson("/api/v1/profiles/{$lea->id}/diary", ['item' => 'tv:1399', 'season_number' => 1, 'episode_number' => $episode])->assertCreated();
        }

        $activity = as_($me)->getJson('/api/v1/social/profiles/lea/activity')->assertOk()->json();
        expect(array_column($activity['data'], 'kind'))->toBe(['watched', 'list', 'review', 'liked', 'watched'])
            ->and($activity['data'][0]['episodes_count'])->toBe(2)
            ->and($activity['data'][0]['title']['item_id'])->toBe('tv:1399')
            ->and($activity['data'][3]['created_at'])->toBe('2026-11-21T10:00:00+00:00')
            // The review and the watched title both stay: it is the list of her actions.
            ->and($activity['data'][4]['title']['item_id'])->toBe('movie:600')
            ->and($activity['data'][4]['created_at'])->toBe('2026-11-20T20:00:00+00:00')
            ->and($activity['next'])->toBeNull();

        // A private account: its followers only.
        $lea->forceFill(['is_private' => true])->save();
        as_($me)->getJson('/api/v1/social/profiles/lea/activity')->assertForbidden();
        follows($me, $lea);
        as_($me)->getJson('/api/v1/social/profiles/lea/activity')->assertOk()->assertJsonCount(5, 'data');
    });

    it('lists the titles a member watched, with the date', function () {
        $lea = socialMember('lea');
        watch($lea, 600, '2026-11-20T20:00:00Z');
        watch($lea, 601, '2026-11-21T20:00:00Z');

        as_(socialMember('me'))->getJson('/api/v1/social/profiles/lea/watched')->assertOk()
            ->assertJsonPath('data.*.item_id', ['movie:601', 'movie:600'])
            ->assertJsonPath('data.1.watched_at', '2026-11-20T20:00:00+00:00');
    });

    it('« Pour toi »: the reviews and lists of the whole network, the most interesting first', function () {
        [$me, $lea, $max, $zoe] = [socialMember('me'), socialMember('lea'), socialMember('max'), socialMember('zoe')];
        $private = socialMember('ana', ['is_private' => true]);
        // Not followed: Pour toi shows them anyway.
        as_($lea)->putJson("/api/v1/profiles/{$lea->id}/tmdb/ratings/movie/700", ['value' => 7])->assertOk();
        as_($max)->putJson("/api/v1/profiles/{$max->id}/tmdb/ratings/movie/701", ['value' => 9, 'comment' => 'Une claque.'])->assertOk();
        $liked = TmdbRating::query()->where('profile_id', $max->id)->firstOrFail();
        DB::table('review_likes')->insert([
            ['profile_id' => $lea->id, 'tmdb_rating_id' => $liked->id, 'created_at' => now()],
            ['profile_id' => $zoe->id, 'tmdb_rating_id' => $liked->id, 'created_at' => now()],
        ]);
        as_($zoe)->postJson('/api/v1/social/lists', ['title' => 'Cultes', 'items' => ['movie:550']])->assertCreated();
        // Neither a private account I don't follow, nor mine, nor a watched title.
        as_($private)->putJson("/api/v1/profiles/{$private->id}/tmdb/ratings/movie/702", ['value' => 8, 'comment' => 'Privé'])->assertOk();
        as_($me)->putJson("/api/v1/profiles/{$me->id}/tmdb/ratings/movie/703", ['value' => 8, 'comment' => 'Le mien'])->assertOk();
        watch($lea, 600);

        $feed = as_($me)->getJson('/api/v1/social/feed/for-you')->assertOk()->json();
        // The liked, written review first; then the list, then the stars alone.
        expect(array_map(fn ($item) => $item['review']['author']['username'] ?? $item['list']['author']['username'], $feed['data']))
            ->toBe(['max', 'zoe', 'lea'])
            ->and(array_column($feed['data'], 'kind'))->toBe(['review', 'list', 'review'])
            ->and($feed['next'])->toBeNull();

        // Muted or blocked: left out.
        as_($me)->postJson('/api/v1/social/profiles/max/mute')->assertOk();
        as_($me)->postJson('/api/v1/social/profiles/zoe/block')->assertOk();
        expect(array_column(as_($me)->getJson('/api/v1/social/feed/for-you')->json('data'), 'kind'))->toBe(['review']);

        // What the followed profiles watched and liked comes too.
        follows($me, $lea);
        like($lea, 601);
        expect(array_column(as_($me)->getJson('/api/v1/social/feed/for-you')->json('data'), 'kind'))
            ->toEqualCanonicalizing(['review', 'watched', 'liked']);
    });

    it('« Pour toi »: pages of 20, several voices on a page', function () {
        $me = socialMember('me');
        $busy = socialMember('busy');
        $other = socialMember('other');
        foreach (range(1, 22) as $i) {
            as_($busy)->putJson("/api/v1/profiles/{$busy->id}/tmdb/ratings/movie/".(800 + $i), ['value' => 8, 'comment' => "Avis {$i}"])->assertOk();
        }
        as_($other)->putJson("/api/v1/profiles/{$other->id}/tmdb/ratings/movie/900", ['value' => 6])->assertOk();

        $first = as_($me)->getJson('/api/v1/social/feed/for-you')->assertOk()->json();
        expect($first['data'])->toHaveCount(20)
            ->and($first['next'])->toBe(2)
            // The other voice comes high, despite the stars alone.
            ->and(array_search('other', array_map(fn ($item) => $item['review']['author']['username'], $first['data']), true))
            ->toBeLessThan(5);
        $second = as_($me)->getJson('/api/v1/social/feed/for-you?page=2')->assertOk()->json();
        expect($second['data'])->toHaveCount(3)->and($second['next'])->toBeNull();
    });
});

describe('the title page', function () {
    it('shows the followed profiles who watched it, their average, the popular reviews and the lists', function () {
        [$me, $lea, $max, $zoe] = [socialMember('me'), socialMember('lea'), socialMember('max'), socialMember('zoe')];
        follows($me, $lea);
        follows($me, $max);
        watch($lea, 550);
        socialReview($max, 550, 6);
        $popular = socialReview($zoe, 550, 9, 'Chef-d’œuvre');
        DB::table('review_likes')->insert(['profile_id' => $lea->id, 'tmdb_rating_id' => $popular->id, 'created_at' => now()]);
        socialReview(socialMember('ana', ['is_private' => true]), 550, 2, 'Privé');
        as_($lea)->postJson('/api/v1/social/lists', ['title' => 'Cultes', 'items' => ['movie:550']])->assertCreated();

        as_($me)->getJson('/api/v1/social/titles/movie/550')->assertOk()
            ->assertJsonPath('data.friends.*.username', ['max', 'lea'])
            ->assertJsonPath('data.friends.0.rating', 6)
            ->assertJsonPath('data.friends.1.rating', null)
            ->assertJsonPath('data.friends_average', 6)
            ->assertJsonPath('data.reviews.*.author.username', ['zoe'])
            ->assertJsonPath('data.reviews.0.likes_count', 1)
            ->assertJsonPath('data.reviews_count', 1)
            ->assertJsonPath('data.lists.0.title', 'Cultes');
    });
});

describe('tastes, blocks and the member page', function () {
    it('computes the tastes in common and suggests accounts', function () {
        [$me, $lea, $max] = [socialMember('me'), socialMember('lea'), socialMember('max')];
        foreach ([550, 551, 552, 553, 554] as $i => $movie) {
            socialReview($me, $movie, 8);
            socialReview($lea, $movie, $i === 0 ? 3 : 8);
        }
        follows($me, $max);
        follows($max, $lea);

        as_($me)->getJson('/api/v1/social/profiles/lea')->assertOk()
            ->assertJsonPath('data.compatibility', ['score' => 80, 'common' => 5]);
        as_($me)->getJson('/api/v1/social/suggestions')->assertOk()
            ->assertJsonPath('data.0.username', 'lea')
            ->assertJsonPath('data.0.reason', 'Suivi par un de vos abonnements')
            ->assertJsonPath('data.0.compatibility', 80);
    });

    it('suggests accounts who watched or liked the same titles', function () {
        [$me, $lea, $max] = [socialMember('me'), socialMember('lea'), socialMember('max')];
        // Watched and liked on the first launch, before any rating (developer's request, 11/12/2026).
        foreach ([550, 551, 552] as $movie) {
            ProfileItem::factory()->for($me)->watched()->create(['item_id' => "movie:{$movie}", 'type' => ItemType::Movie]);
            ProfileItem::factory()->for($lea)->create(['item_id' => "movie:{$movie}", 'type' => ItemType::Movie, 'is_liked' => true]);
        }
        ProfileItem::factory()->for($max)->watched()->create(['item_id' => 'movie:550', 'type' => ItemType::Movie]);
        ProfileItem::factory()->for($max)->watched()->create(['item_id' => 'movie:999', 'type' => ItemType::Movie]);

        as_($me)->getJson('/api/v1/social/suggestions')->assertOk()
            ->assertJsonPath('data.0.username', 'lea')
            ->assertJsonPath('data.0.reason', '3 titres en commun')
            ->assertJsonPath('data.1.username', 'max')
            ->assertJsonPath('data.1.reason', 'Un titre en commun');
    });

    it('blocks everywhere', function () {
        [$me, $lea] = [socialMember('me'), socialMember('lea')];
        follows($me, $lea);
        follows($lea, $me);
        $review = socialReview($lea, 550, 7, 'Bof');

        as_($me)->postJson('/api/v1/social/profiles/lea/block')->assertOk();
        expect(DB::table('profile_follows')->count())->toBe(0);
        as_($me)->getJson('/api/v1/social/profiles/lea')->assertOk()->assertJsonPath('data.is_blocked', true)->assertJsonPath('data.can_view', false);
        as_($lea)->getJson('/api/v1/social/profiles/me')->assertNotFound();
        as_($lea)->postJson('/api/v1/social/profiles/me/follow')->assertForbidden();
        as_($me)->getJson("/api/v1/social/reviews/{$review->id}")->assertNotFound();
        as_($me)->getJson('/api/v1/social/search?query=le')->assertOk()->assertJsonCount(0, 'data');
        as_($me)->getJson('/api/v1/social/hidden')->assertOk()->assertJsonPath('blocked.0.username', 'lea');

        as_($me)->deleteJson('/api/v1/social/profiles/lea/block')->assertOk();
        as_($me)->getJson("/api/v1/social/reviews/{$review->id}")->assertOk();
    });

    it('keeps the rating prompt setting and the first launch, no 4 favorites', function () {
        $lea = socialMember('lea');
        as_($lea)->putJson("/api/v1/profiles/{$lea->id}", [
            'rate_after_watching' => false,
            'onboarded' => true,
        ])->assertOk()
            ->assertJsonMissingPath('data.pinned_titles')
            ->assertJsonPath('data.rate_after_watching', false)
            ->assertJsonPath('data.onboarded', true);

        // « Mes 4 favoris » removed (developer's request, 23/11/2026).
        as_(socialMember('max'))->getJson('/api/v1/social/profiles/lea')->assertOk()
            ->assertJsonMissingPath('data.pinned');
        // A new account has its first launch to do.
        expect(app(Accounts::class)->create('Nina', 'nina@example.com', 'nina', true)->onboarded_at)->toBeNull();
    });
});

describe('reports and moderation', function () {
    it('reports what one sees, hides it and tells who is concerned', function () {
        [$me, $lea] = [socialMember('me'), socialMember('lea')];
        $review = socialReview($lea, 550, 1, 'Insultes');

        as_($me)->postJson('/api/v1/social/reports', ['type' => 'review', 'id' => $review->id, 'reason' => 'harassment'])->assertCreated();
        as_($me)->postJson('/api/v1/social/reports', ['type' => 'review', 'id' => $review->id, 'reason' => 'hate', 'details' => 'Encore'])->assertCreated();
        expect(Report::query()->sole()->reason)->toBe('hate');
        as_($lea)->postJson('/api/v1/social/reports', ['type' => 'review', 'id' => $review->id, 'reason' => 'spam'])->assertUnprocessable();
        as_($me)->postJson('/api/v1/social/reports', ['type' => 'list', 'id' => 999, 'reason' => 'spam'])->assertNotFound();

        $this->artisan('vixeo:reports')->assertSuccessful()->expectsOutputToContain('Insultes');
        $this->artisan('vixeo:moderate', ['report' => Report::query()->value('id'), 'action' => 'hide', '--reason' => 'Propos insultants'])->assertSuccessful();

        as_($me)->getJson("/api/v1/social/reviews/{$review->id}")->assertNotFound();
        as_($me)->getJson('/api/v1/social/titles/movie/550')->assertOk()->assertJsonPath('data.reviews_count', 0);
        expect(SocialNotification::query()->where('profile_id', $lea->id)->value('data'))
            ->toBe(['text' => 'Votre avis sur Film 550 a été masqué par la modération : Propos insultants'])
            ->and(SocialNotification::query()->where('profile_id', $me->id)->value('type'))->toBe('moderation');

        $this->artisan('vixeo:moderate', ['report' => Report::query()->value('id'), 'action' => 'restore', '--reason' => 'Après appel'])->assertSuccessful();
        as_($me)->getJson("/api/v1/social/reviews/{$review->id}")->assertOk();
    });
});

describe('sent in a message', function () {
    it('sends a title, a review or a list as a card', function () {
        [$me, $lea] = [socialMember('me'), socialMember('lea')];
        $conversation = as_($me)->postJson('/api/v1/messages/with/lea')->assertSuccessful()->json('conversation_id');
        $review = socialReview($lea, 550, 9, 'À voir');

        as_($me)->postJson("/api/v1/messages/{$conversation}", ['share' => ['type' => 'title', 'id' => 'movie:550']])->assertCreated()
            ->assertJsonPath('data.shared.type', 'title')
            ->assertJsonPath('data.shared.title', 'Fight Club')
            ->assertJsonPath('data.body', '');
        as_($me)->postJson("/api/v1/messages/{$conversation}", ['body' => 'Lis ça', 'share' => ['type' => 'review', 'id' => (string) $review->id]])->assertCreated()
            ->assertJsonPath('data.shared.author.username', 'lea')
            ->assertJsonPath('data.shared.excerpt', 'À voir');
        as_($me)->postJson("/api/v1/messages/{$conversation}", ['share' => ['type' => 'list', 'id' => '999']])->assertNotFound();
        // A member's page (« Partager le profil » → « Envoyer à un ami »).
        as_($me)->postJson("/api/v1/messages/{$conversation}", ['share' => ['type' => 'profile', 'id' => 'lea']])->assertCreated()
            ->assertJsonPath('data.shared.type', 'profile')
            ->assertJsonPath('data.shared.author.username', 'lea');
        as_($me)->postJson("/api/v1/messages/{$conversation}", ['share' => ['type' => 'profile', 'id' => 'nobody']])->assertNotFound();

        // A comment (« Envoyer à un ami » of a comment).
        $comment = as_($lea)->postJson('/api/v1/social/titles/movie/550/comments', ['body' => 'Quelle fin !'])->assertCreated()->json('data.id');
        as_($me)->postJson("/api/v1/messages/{$conversation}", ['share' => ['type' => 'comment', 'id' => (string) $comment]])->assertCreated()
            ->assertJsonPath('data.shared.type', 'comment')
            ->assertJsonPath('data.shared.comment_id', $comment)
            ->assertJsonPath('data.shared.item_id', 'movie:550')
            ->assertJsonPath('data.shared.excerpt', 'Quelle fin !')
            ->assertJsonPath('data.shared.author.username', 'lea');
    });
});
