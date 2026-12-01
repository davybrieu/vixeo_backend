<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    | TMDb (metadata). Use the "API Read Access Token" (v4 bearer, recommended)
    | or the v3 API key. Responses are cached in the default cache store (Redis).
    */
    'tmdb' => [
        'token' => env('TMDB_READ_ACCESS_TOKEN'),
        'api_key' => env('TMDB_API_KEY'),
        'base_url' => env('TMDB_BASE_URL', 'https://api.themoviedb.org/3'),
        'image_base_url' => env('TMDB_IMAGE_BASE_URL', 'https://image.tmdb.org/t/p/'),
        'language' => env('TMDB_LANGUAGE', 'fr-FR'),
        'region' => env('TMDB_REGION', 'FR'),
        'cache_store' => env('TMDB_CACHE_STORE'),
        // Cache durations in seconds.
        'ttl' => [
            'lists' => 3600,
            'details' => 86400,
            'search' => 3600,
            'genres' => 604800,
            // Age ratings (certifications) of list items, fetched in batches.
            'ratings' => 604800,
            // Title logos of the home rows (TitleLogos), fetched in batches.
            'images' => 604800,
        ],
    ],

    /*
    | Subtitles (docs/lecture.md): Vixeo's own OpenSubtitles.com consumer API key, and optionally
    | its account (higher daily download quota). Files are cached, so each is downloaded once.
    */
    'opensubtitles' => [
        'api_key' => env('OPENSUBTITLES_API_KEY'),
        'username' => env('OPENSUBTITLES_USERNAME'),
        'password' => env('OPENSUBTITLES_PASSWORD'),
        'base_url' => env('OPENSUBTITLES_BASE_URL', 'https://api.opensubtitles.com/api/v1'),
        // OpenSubtitles asks for the app name and version.
        'user_agent' => env('OPENSUBTITLES_USER_AGENT', 'Vixeo v1.0'),
    ],

    /*
    | Moments to skip (opening / end credits, recap, preview): TheIntroDB. Works without a key
    | (5 000 lookups a day); a key raises it to 100 000.
    */
    'theintrodb' => [
        'api_key' => env('THEINTRODB_API_KEY'),
        'base_url' => env('THEINTRODB_BASE_URL', 'https://api.theintrodb.org/v4'),
    ],

    /*
    | Cinema showtimes (docs/cinemas.md): API Cinéma (https://api-cinema.com), copied by
    | `cinemas:sync` every 30 minutes. `daily_requests`: the day's budget of requests (in
    | `timezone`), spread over the day's runs; `days`: how far ahead a full walk reads.
    */
    'api_cinema' => [
        'key' => env('API_CINEMA_KEY', ''),
        'base_url' => env('API_CINEMA_BASE_URL', 'https://api.api-cinema.com/v1'),
        'country' => env('API_CINEMA_COUNTRY', 'FR'),
        'daily_requests' => (int) env('API_CINEMA_DAILY_REQUESTS', 100),
        'days' => (int) env('API_CINEMA_DAYS', 7),
        // What is copied: `nearby` (by default), the showtimes around the places the apps look at
        // (enough for the free plan); `country`, every showtime of the country (Pro plan at least).
        'scope' => env('API_CINEMA_SCOPE', 'nearby'),
        // Around each place: the radius asked of API Cinéma (above 10 km: Pro plan).
        'radius_km' => (int) env('API_CINEMA_RADIUS_KM', 10),
        // A place is copied again after this many hours, while the apps look at it (14 days).
        'refresh_hours' => (int) env('API_CINEMA_REFRESH_HOURS', 12),
        'timezone' => env('API_CINEMA_TIMEZONE', 'Europe/Paris'),
        // The cinemas' logos: the icon of their website (App\Services\Cinemas\CinemaLogos).
        'logo_service' => env('CINEMA_LOGO_SERVICE', 'https://www.google.com/s2/favicons'),
    ],

    /*
    | Addresses and towns for the cinemas near a place: the Géoplateforme's geocoding (IGN, the
    | national address base), free and without a key.
    */
    'geocoding' => [
        'base_url' => env('GEOCODING_BASE_URL', 'https://data.geopf.fr/geocodage'),
    ],

    /*
    | GIFs of the comments (GIPHY, docs/social.md): searched by the API for the apps (`GET /gifs`).
    | Empty key: no GIFs. A beta key allows 100 requests an hour; ask GIPHY for a production key.
    */
    'giphy' => [
        'key' => env('GIPHY_API_KEY', ''),
        'base_url' => env('GIPHY_BASE_URL', 'https://api.giphy.com/v1'),
        // Highest rating of the GIFs shown (g, pg, pg-13, r).
        'rating' => env('GIPHY_RATING', 'pg-13'),
    ],

    /*
    | Translation of the comments into French (DeepL, docs/social.md), once, when one is written.
    | Empty key: no translation. A key of the free plan ends with `:fx` (api-free.deepl.com).
    */
    'deepl' => [
        'key' => env('DEEPL_API_KEY', ''),
        'base_url' => env('DEEPL_BASE_URL'),
    ],

    /*
    | Additional ratings shown only in the title's ratings modal (MDBList).
    */
    'mdblist' => [
        'api_key' => env('MDBLIST_API_KEY', ''),
        'base_url' => env('MDBLIST_BASE_URL', 'https://api.mdblist.com'),
        'daily_requests' => (int) env('MDBLIST_DAILY_REQUESTS', 900),
        'cache_store' => env('MDBLIST_CACHE_STORE'),
        'ttl' => [
            'ratings' => 259200,
            'unknown' => 86400,
        ],
    ],

    /*
    | IMDb ratings (docs/notes.md): the datasets of IMDb (title.ratings, title.episode), imported
    | every day by `php artisan imdb:import` into imdb_ratings / imdb_episodes.
    */
    'imdb' => [
        'datasets_url' => env('IMDB_DATASETS_URL', 'https://datasets.imdbws.com'),
    ],

    /*
    | Where installed apps can find a release if an in-app download is unavailable. The API has no
    | website; use the public GitHub releases page as the fallback.
    */
    'app_updates' => [
        'github_repository' => env('APP_UPDATES_GITHUB_REPOSITORY', 'davybrieu/vixeo_frontend'),
        // An empty variable falls back to the GitHub releases page.
        'android_url' => env('ANDROID_UPDATE_URL') ?: 'https://github.com/davybrieu/vixeo_frontend/releases',
        'ios_url' => env('IOS_UPDATE_URL') ?: 'https://github.com/davybrieu/vixeo_frontend/releases',
        'windows_url' => env('WINDOWS_UPDATE_URL') ?: 'https://github.com/davybrieu/vixeo_frontend/releases',
    ],

    /*
    | Push notifications through Firebase Cloud Messaging (docs/notifications.md): the service
    | account key of the Firebase project, as a path to its JSON file (outside the repository),
    | or the JSON itself encoded in base64 ("base64:…"). Empty: no push notification.
    */
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),
    ],

    /*
    | « Continuer avec Google / Apple » (docs/connexion-sociale.md): the API is the OAuth client,
    | the apps never see these settings. Empty: the button says the sign-in isn't available yet.
    | Google: a « Web application » OAuth client, redirect URI
    | {API_URL}/api/v1/auth/social/google/callback.
    | Apple: a Services ID (client_id) of the team, return URL
    | {API_URL}/api/v1/auth/social/apple/callback, and a « Sign in with Apple » key: its id and
    | the .p8 file (a path out of the repository, "base64:…" or the PEM itself).
    */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'),
        'team_id' => env('APPLE_TEAM_ID'),
        'key_id' => env('APPLE_KEY_ID'),
        'private_key' => env('APPLE_PRIVATE_KEY'),
    ],

    /*
    | Phone number verified by SMS (« Retrouver mes amis », docs/social.md): a six-digit code sent
    | by Twilio (`twilio`), or written in the log (`log`, outside production only). Empty: the apps
    | say the verification isn't available yet. Only to the countries listed (SMS fraud), and at
    | most `daily_limit` codes a day for the whole API.
    */
    'sms' => [
        'driver' => env('SMS_DRIVER'),
        'countries' => env('SMS_COUNTRIES', 'FR,BE,CH,LU,MC'),
        'daily_limit' => (int) env('SMS_DAILY_LIMIT', 100),
    ],

    /*
    | Twilio (SMS_DRIVER=twilio): the account SID and auth token of the console, and the sender: a
    | Messaging Service (TWILIO_MESSAGING_SERVICE_SID), else a number or an alphanumeric sender
    | (TWILIO_FROM, « Vixeo » where the country allows it).
    */
    'twilio' => [
        'sid' => env('TWILIO_ACCOUNT_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
        'messaging_service' => env('TWILIO_MESSAGING_SERVICE_SID'),
        'base_url' => env('TWILIO_BASE_URL', 'https://api.twilio.com/2010-04-01'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
