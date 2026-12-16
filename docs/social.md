# Fonctions sociales : réseaux, compte privé, J'aime, notifications, fil d'actualité, listes, activité

Demande du développeur, 21/11/2026, sur le modèle de Twitter. Le reste des pages de profil (pseudo,
biographie, abonnés, listes publiques, « Partager ») est décrit dans `CLAUDE.md` (« Recherche de
membres »). Les liens publics ouvrent le frontend Flutter à `VIXEO_APP_URL/member/{username}`.

## Réseaux sociaux du profil

`PUT /profiles/{id}` avec `social_links` : un compte par réseau, `instagram`, `facebook`, `x`, `tiktok`,
`youtube` et `website` (une adresse). **Plus de Letterboxd** (demande du développeur, 11/12/2026),
**ni de Threads ni de Bluesky** (16/12/2026) : envoyés par une appli d'avant, ils sont ignorés ; les
comptes gardés ont été effacés. On peut taper le pseudo,
`@pseudo` ou l'adresse de la page : l'API garde le pseudo (`App\Support\SocialLinks::normalize`),
vérifie sa forme (« Ce compte X n'est pas valide. ») et ajoute `https://` à un site sans lui.
Seuls les réseaux envoyés changent ; `null` en retire un.

Renvoyés (profil, `GET /profiles`, page d'un membre `GET /social/profiles/{pseudo}`, page du site)
dans l'ordre ci-dessus : `[{network, label, handle, url}]`. Le site n'affiche que des liens (rien
n'est chargé depuis ces réseaux : aucun service tiers).

## Photo de profil (23/11/2026)

À côté des avatars du catalogue (`GET /avatars`), un profil peut avoir **sa propre photo**
(demande du développeur), montrée à la place de l'avatar partout où le profil apparaît :
`photo_url` du profil (`GET /profiles`), des cartes du réseau social (`SocialCards::identity` :
recherche, abonnés, fil, avis, commentaires, page d'un membre), de la messagerie, de l'auteur d'une
notification et de la page de profil Flutter (`VIXEO_APP_URL/member/{username}`). `null` : l'avatar.

- `POST /profiles/{id}/photo` (multipart, champ `photo` : JPEG, PNG ou WebP, 128 à 4 096 pixels de
  côté, 8 Mo au plus ; 30 par heure) : l'appli envoie le carré qu'on a cadré ; l'API en garde le
  carré central, le tourne à l'endroit (orientation EXIF d'un JPEG), le ramène à 512 pixels et le
  réencode en WebP (JPEG si le serveur n'a pas WebP) : **rien du fichier d'origine n'est gardé**
  (lieu de la prise de vue, appareil…). Remplace la photo précédente (fichier supprimé).
- `DELETE /profiles/{id}/photo` : retour à l'avatar (gardé pendant tout ce temps).
- `GET /profile-photos/{nom}` : **publique** (les images se chargent sans jeton), comme le nom du
  profil ; nom aléatoire de 40 caractères, changé à chaque photo : gardée un an par les applis
  (`Cache-Control: immutable`). Fichiers sur le disque privé (`App\Services\ProfilePhotos`),
  supprimés avec le compte (`photo_url` dans l'export).
- Modération : un profil signalé pour sa photo → `vixeo:moderate … photo` la retire sans suspendre
  le profil (`docs/moderation.md`).

## Couverture (24/11/2026)

En haut de la page d'un profil, une **couverture** (bannière 3:1, demande du développeur) : une
couverture du catalogue ou **sa propre image**.

- `GET /covers` : le catalogue (`resources/covers/catalog.json`, `App\Services\CoverCatalog`),
  par style (Dégradés, Lumières, Motifs, Cinéma). Une couverture n'est pas une image : `pattern`
  (`linear`, `glow`, `stripes`, `dots`, `waves`, `grid`, `film`, `spotlight`, `curtain`, `stars`),
  `colors` (#RRGGBB, le fond d'abord) et `angle` (dégradé) ; **les applis la dessinent** (rien à
  télécharger, aucune licence). Un motif inconnu d'une appli : un dégradé de ses couleurs. Ne
  jamais renommer ni supprimer un id utilisé.
- **Un nouveau profil reçoit une couverture du catalogue au hasard** (inscription et
  `POST /profiles`, sauf `cover` choisie) ; les profils d'avant l'ont reçue de la même façon
  (migration `add_cover_to_profiles`).
- `cover` (id du catalogue) se change par `PUT /profiles/{id}` ; `cover_url` (son image, `null` :
  la couverture du catalogue) est dans `GET /profiles` et la page d'un membre
  (`GET /social/profiles/{pseudo}`), pas dans les listes de comptes.
- `POST /profiles/{id}/cover` (multipart, champ `cover` : JPEG, PNG ou WebP, 600 × 200 à 4 096
  pixels de côté, 8 Mo au plus ; même limite d'envois que les photos) : l'appli envoie la bannière
  qu'on a cadrée ; l'API en garde la partie centrale au format 3:1, 1 500 × 500 pixels au plus,
  réencodée sans les métadonnées du fichier (`App\Services\ProfileCovers`, même traitement que les
  photos : `ProfileImages`). `DELETE /profiles/{id}/cover` : retour à la couverture du catalogue.
- `GET /profile-covers/{nom}` : publique, comme les photos ; fichiers supprimés avec le profil ou le
  compte (`cover` et `cover_url` dans l'export). Modération : `vixeo:moderate … cover` retire
  l'image signalée (`docs/moderation.md`).

## Compte privé et demandes d'abonnement

`is_private` (`PUT /profiles/{id}`). Comme Twitter : nom, @pseudo, avatar, biographie, réseaux et
compteurs restent visibles ; **listes, J'aime, avis, abonnés et abonnements**
ne le sont que par le profil lui-même et ses **abonnés acceptés** (`can_view` de la page d'un
membre ; sinon ces routes répondent 403 « Ce compte est privé. »). Le compte reste trouvable dans
la recherche (`is_private` dans chaque résultat).

- `POST /social/profiles/{pseudo}/follow` : compte public → suivi tout de suite
  (`follow_status: following`) ; compte privé → **demande** (`requested`, ligne de
  `profile_follows` avec `accepted_at` nul). `DELETE` retire l'abonnement ou la demande.
- `GET /social/requests` : demandes reçues par le profil actif ; `POST /social/requests/{pseudo}/accept`,
  `DELETE /social/requests/{pseudo}` (refuser).
- Un compte qui redevient public accepte toutes les demandes en attente.
- `Profile::following()` / `followers()` et leurs compteurs ne comptent que les abonnements acceptés.
  Écritures : `App\Services\Social\Follows` uniquement.

## Confidentialité : moteurs de recherche, numéro, amis retrouvés (01/12/2026)

Section « Confidentialité » des « Paramètres » de l'appli (demande du développeur, 01/12/2026) :
« Compte privé » (ci-dessus), et :

- **`show_in_search_engines`** (`PUT /profiles/{id}`, vrai par défaut) : « Afficher mon profil dans
  les moteurs de recherche ». La page d'un membre donne `indexable` (public et réglage activé ;
  jamais un compte privé), que la page web d'un profil (`vixeo.app/member/{pseudo}`) doit traduire
  par `noindex`. Aujourd'hui ces pages demandent d'être connecté : aucun moteur ne les voit encore.
- **Numéro vérifié par SMS** (`App\Services\PhoneVerifications`, `App\Support\PhoneNumber`) :
  `GET /me/phone` (`phone` en E.164 et `display`, null sans numéro vérifié ; `available` : des SMS
  peuvent partir ; `countries` : où, avec l'indicatif), `POST /me/phone` (`phone` national avec
  `country`, ou international ; un code à six chiffres par SMS, 10 minutes), `POST /me/phone/verify`
  (`code` ; 5 erreurs : nouveau code), `DELETE /me/phone`. Un numéro par compte. Seulement vers les
  pays de `SMS_COUNTRIES` (France : mobiles 06 / 07) ; au plus 5 codes par heure et par compte, 5
  par jour et par numéro, `SMS_DAILY_LIMIT` par jour pour toute l'API (fraude aux SMS). Envoi :
  `App\Services\Sms\Sms`, Twilio (`SMS_DRIVER=twilio`, `TWILIO_*`) ou le journal hors production
  (`log`) ; vide : `available: false`, 503. Colonnes `users.phone` (**chiffrée**), `phone_hash`
  (SHA-256, unique), `phone_verified_at`.
- **`discoverable_by_contacts`** (`PUT /profiles/{id}`, vrai par défaut) : « Laisser mes amis me
  retrouver ». **« Retrouver mes amis »** : `POST /social/contacts/match` (`hashes` : SHA-256 en
  hexadécimal des adresses des contacts du téléphone, sans espaces et en minuscules, et de leurs
  numéros en E.164 ; 1 000 par requête, 30 requêtes par heure ; rien n'est gardé ;
  `App\Services\Social\ContactMatches`) : les membres qui se laissent retrouver, par leur adresse
  (`users.email_hash`, tenue à jour par `User`) ou leur numéro vérifié ; jamais soi-même, un compte
  bloqué dans un sens ou l'autre, suspendu ou sans pseudo ; chacun avec `follow_status`, par nom,
  200 au plus.

## J'aime sur les avis

`PUT` / `DELETE /social/reviews/{review_id}/like` (`App\Services\Social\ReviewLikes`, table
`review_likes`). `review_id` est donné par les avis d'un membre (`GET /social/profiles/{pseudo}/reviews`,
avec `likes_count` et `liked`) et par « Mes avis » (`likes_count`). Pas son propre avis (422), ni
celui d'un compte privé qu'on ne suit pas (403).

## Notifications

Table `social_notifications` (`App\Services\Social\SocialNotifications`), une ligne par chose faite
par un autre profil, la dernière gardée (aimer de nouveau = la même notification, non lue) :

| `type` | Quand | Push |
| --- | --- | --- |
| `follow` | quelqu'un suit le profil (ou une demande acceptée, déjà lue) | « Nouvel abonné » |
| `follow_request` | quelqu'un demande à suivre le compte privé | « Demande d'abonnement » |
| `follow_accepted` | le compte privé accepte la demande du profil | « Demande acceptée » |
| `review_like` | quelqu'un aime un avis du profil (`review`) | « J'aime » |
| `review_comment` | quelqu'un commente un avis du profil (`review`, `comment`) | « Nouveau commentaire » |
| `list_like` | quelqu'un aime une liste du profil (`list`) | « J'aime » |
| `list_comment` | quelqu'un commente une liste du profil (`list`, `comment`) | « Nouveau commentaire » |
| `moderation` | une décision de la modération (`text`, `docs/moderation.md`) | « Modération » |

Une action annulée (désabonnement, demande retirée ou refusée, J'aime retiré) retire sa
notification. Routes (profil unique du compte, résolu automatiquement) : `GET /notifications`
(20 par page, `unread_count`), `GET /notifications/count` (la pastille de la navigation),
`POST /notifications/read` (tout lu, à l'ouverture de la page).

**Push** : envoyées après la réponse (`dispatch()->afterResponse()`, sans file d'attente) aux
applis du profil dont le réglage `social` est actif (`PUT /push/device`, `social`, vrai par défaut ;
une ancienne appli qui ne l'envoie pas ne le change pas), canal Android `social`, `data.path` :
la page du membre (`follow`, `follow_accepted`) ou `/notifications`.

**Prochains épisodes** : `GET /notifications/episodes` (demande du développeur : la page
Notifications de l'appli les montre ; ce n'est pas l'ancienne route `episodes/upcoming`) : pour les
séries de « À voir » du compte, `upcoming` = le prochain épisode connu de
chacune (TMDb `next_episode_to_air`), le plus proche d'abord, et `recent` = les épisodes sortis
depuis moins de 7 jours. `available_at` est l'heure estimée de `UpcomingEpisodes::availableAt`
(jamais trop tôt), comme les notifications des nouveaux épisodes (`docs/notifications.md`).

## Le réseau social des films et séries (23/11/2026)

Demande du développeur : « un réseau social comme Twitter, mais sans tweet de texte ». **Toute
publication porte sur une œuvre** : un avis, un visionnage, un J'aime ou une liste ; on discute
dans les commentaires. Tout ce qu'un profil publie est vu de tous s'il est public, de ses
abonnés acceptés s'il est privé, jamais d'un profil bloqué (dans un sens ou l'autre), et plus du
tout une fois suspendu ou masqué par la modération (`App\Services\Social\Audience`,
`docs/moderation.md`). Les profils enfants n'y ont pas accès. Formes JSON communes :
`App\Services\Social\SocialCards` (un profil, un avis, une liste, un commentaire).

### Fil d'actualité : « Pour toi » et « Abonnements »

« Fil d'actualité » dans les applis (renommé le 23/11/2026, demande du développeur ; l'adresse de
l'appli est `/feed`, en anglais comme toutes ses adresses depuis le 30/11/2026). Deux onglets, **« Pour toi » par défaut** (demande du développeur,
23/11/2026). Le fil montre **les avis, les titres vus, les J'aime et les listes** (demande du
développeur, 23/11/2026).

Table `social_activities` (`App\Services\Social\Activities`) : un **avis** (nouveau, ou avec un
nouveau commentaire : il remonte), un **visionnage** (une entrée de `diary_entries`), un **J'aime**
(`liked`, `profile_item_id` : l'item de la synchro ; écrit par `ProfileSync::push` quand un film ou
une série devient aimé, supprimé quand il ne l'est plus ; aimé de nouveau, il remonte) et une
**liste** (dès son premier titre). `kind` = `review` (`review`), `list` (`list`), `watched`
(`title`, les 3 premiers `profiles`, `profiles_count`, `episodes_count`, `rewatch`) ou `liked`
(`title`, `profiles`, `profiles_count`) : les visionnages et les J'aime d'un même titre sont
regroupés dans une page (« Léa, Max et 1 autre ont vu… », « Léa et Max aiment… »), et omis quand le
même profil a publié un avis du même titre dans la page.

**Avis du fil** (demande du développeur, 16/12/2026 : « afficher les reviews ») : depuis le 09/12/2026, un
avis de film ou de série s'écrit en commentaire noté du titre ; la carte de l'avis (`SocialCards::reviews`)
prend alors **son texte** (`comment`) et ses spoilers, et donne `title_comment_id` (ce commentaire, qui
porte les J'aime et les réponses ; null pour un avis d'épisode).

**« Pour toi »** (`GET /social/feed/for-you?page=`, `Feed::forYou`) : les avis et les listes de
tout le réseau que le profil peut voir (pas les siens, ni ceux des profils masqués ou bloqués ; les
300 plus récents), plus les titres vus et aimés **des profils qu'il suit** (les 200 plus récents),
des 30 derniers jours, classés : une liste vaut un peu plus qu'un avis, un avis écrit plus que des
étoiles seules, un titre vu ou aimé moins (davantage quand plusieurs abonnements l'ont vu ou
aimé) ; chaque J'aime et chaque commentaire ajoutent, comme les goûts en commun avec l'auteur
(`Taste::compatibilities`) et le fait de le suivre ; puis le score baisse avec l'âge (environ de
moitié en 2 jours). Plusieurs voix par page : chaque publication précédente d'un même auteur fait
baisser les suivantes. 20 par page, `next` = la page suivante (null à la fin).

**« Abonnements »** (`GET /social/feed?before=`) : ce qu'ont fait le profil actif et ceux qu'il
suit, le plus récent d'abord, 20 activités par page (`next` : le `before` de la page suivante, null
à la fin). Profils masqués, bloqués ou suspendus et contenus masqués : absents.

### Activité d'un profil (`GET /social/profiles/{pseudo}/activity?before=`)

L'onglet « Activité » de la page d'un profil (demande du développeur, 23/11/2026 : « la liste de
tes actions avec la date ») : ses avis, listes, titres vus et J'aime, **chacun avec sa date**
(`created_at`), le plus récent d'abord, 20 activités par page ; mêmes éléments que le fil, mais
rien n'est omis (un avis et le visionnage du même titre restent tous deux) et les épisodes d'une
même série vus le même jour sont regroupés (`episodes_count`). Compte privé : ses abonnés
acceptés seulement (403), bloqué : 404 (`Feed::activity`).

### Pages d'un profil : « À voir », J'aime, vus

Les onglets de la page d'un profil dans les applis : Activité, Listes, Avis, Aimés, Vus. **« À voir »**
(anciennement « Ma liste », renommée et rangée parmi les listes le 23/11/2026) est le groupe
`favorite` de la synchronisation (`docs/synchronisation.md`), pas une ligne de `profile_lists` :
toujours là, jamais supprimée, sans titre ni description à choisir, triée par date d'ajout ;
`GET /social/profiles/{pseudo}/list`. J'aime : `…/liked` ; **vus** : `GET
/social/profiles/{pseudo}/watched` (films et séries vus, le plus récent d'abord, avec
`watched_at`). Le « Journal » a été supprimé (demande du développeur, 23/11/2026) : ni page, ni
`GET /social/profiles/{pseudo}/diary`, ni `DELETE /profiles/{id}/diary/{entrée}`.

### Listes (`/social/lists…`)

`profile_lists` + `profile_list_items` (`App\Services\Social\Lists`) : un titre (100 caractères),
une description (1 000) et jusqu'à 100 titres **dans l'ordre choisi par l'auteur** ; un « Top 10 »
est une liste comme les autres (plus de `kind` `top` / `list` depuis le 23/11/2026, demande du
développeur). Chaque titre garde ce que la liste en montre (nom, année, images), tiré de TMDb à
l'ajout (`TitleSnapshots`, cache de `TitleSummaries`) : afficher une liste n'interroge pas TMDb.
Routes : `GET /social/lists?item=movie:550&page=` (mes listes, 20 par page, `contains` : la fenêtre
« Ajouter à une liste » des applis, avec « À voir » en tête), `POST /social/lists`, `GET|PUT|DELETE
/social/lists/{id}` (`items` : la liste entière dans le nouvel ordre), `POST
/social/lists/{id}/items` (`item`, ajouté à la fin), `DELETE /social/lists/{id}/items/{type}/{id}`,
`PUT|DELETE /social/lists/{id}/like` (`list_likes`), `GET|POST /social/lists/{id}/comments`,
`GET /social/profiles/{pseudo}/lists` (celles qui ont un titre, sauf pour leur auteur).
**Listes en tendance** (demande du développeur, 11/12/2026 : une rangée de l'accueil des applis) :
`GET /social/lists/trending?page=` (`Lists::trending`) : les listes que le profil peut voir, ni les
siennes ni celles des comptes masqués, d'au moins 3 titres ; les J'aime (×3) et commentaires (×2) des
30 derniers jours d'abord, puis tous les J'aime ; 20 par page, `meta.total`.

**Bannière, type de titres et « ajouts de tous »** (demande du développeur, 15/12/2026, d'après les
listes de Bingers ; migration `add_list_options`) : `title_type` (`all` par défaut, `tv`, `movie` :
un titre d'un autre type est refusé à l'ajout, 422, et écarté d'un `items` envoyé), `open_to_all`
(« Autoriser les ajouts de tous » : tout membre qui voit la liste y ajoute des titres par `POST
…/items`, et retire ceux qu'il a ajoutés ; `profile_list_items.added_by`, `can_remove` de chaque
titre, `can_add` de la liste ; 403 sinon), `banner` (`movie:550` : la bannière est l'image de fond de
ce titre, gardée dans `banner_path`, `banner_url` ; null : automatique). Chaque carte de liste donne
aussi `movies_count`, `shows_count` (« 5 séries • 1 film ») et `backdrops` (images de fond des 3
premiers titres, la bannière automatique des applis, coupées en biais).

**Bannière choisie dans les images d'un titre ou importée** (demande du développeur, 15/12/2026) :
avec `banner`, `banner_image` (un `file_path` de `GET /catalog/{type}/{id}/images`) choisit laquelle
de ses images ; `POST /social/lists/{id}/banner` (multipart `banner`, JPEG / PNG / WebP) importe une
image de l'appareil (`App\Services\Social\ListBanners` : partie centrale 1,8:1, 1 440 × 800,
réencodée sans métadonnées, `profile_lists.banner_file`, servie par `GET /list-banners/{nom}`),
`DELETE …/banner` la retire ; une image importée remplace celle d'un titre et inversement
(`banner_imported`). Fichier supprimé avec la liste ou le compte. `share_url` :
`VIXEO_APP_URL/lists/{id}` (« Partager » des applis).

### Stories des comptes suivis

`GET /social/stories` (`Feed::stories`, demande du développeur, 11/12/2026 : la rangée de stories de
l'accueil des applis) : les comptes suivis (acceptés, ni masqués ni bloqués) qui ont fait quelque
chose (avis, liste, titre vu ou aimé) dans les 7 derniers jours (`Feed::STORY_DAYS`), la plus récente
action d'abord, 50 au plus, chacun avec `latest_activity_id` et `latest_activity_at` : les applis
entourent ceux dont elles n'ont pas encore montré la dernière action et ouvrent leur « Activité » en
stories.

### Avis : spoilers et commentaires

`contains_spoilers` sur un avis (`PUT …/ratings…`, gardé s'il n'est pas envoyé) et sur un
commentaire : les applis masquent le texte derrière « Afficher ». `GET /social/reviews/{id}`
(l'avis comme publication : auteur, J'aime, `comments_count`, réponses comprises). **Les
commentaires d'un avis sont ceux d'un titre** (01/12/2026, voir ci-dessous) : `GET|POST
/social/reviews/{id}/comments` (mêmes paramètres et mêmes cartes que
`/social/titles/{type}/{id}/comments`) ; l'auteur de l'avis est notifié (`review_comment`, avec
`title_comment`) et peut supprimer tout commentaire de son avis (`can_delete`). Les commentaires
d'une **liste** restent dans `social_comments` (`App\Services\Social\Comments`, `GET|POST
/social/lists/{id}/comments`, `DELETE /social/comments/{id}`).

### Commentaires d'un film ou d'une série, comme sur Twitter (30/11/2026)

Demande du développeur : « système de commentaire à la Twitter sur les films / séries ». Un membre
(avec un pseudo) écrit sur le titre ; **tout commentaire peut recevoir des réponses** (un fil, sur
autant de niveaux qu'on veut) et des J'aime. Table `title_comments` (`media_type`, `tmdb_id`,
`parent_id` : le commentaire auquel il répond, `title` : le nom du titre gardé à l'écriture,
`body` 500 caractères au plus, `contains_spoilers`, `likes_count`, `replies_count`, `hidden_at`),
`title_comment_likes` ; écritures par `App\Services\Social\TitleComments` uniquement.

- `GET /social/titles/{type}/{id}/comments?sort=popular|recent&page=` : les commentaires du titre
  (pas les réponses), 20 par page (`meta` : `current_page`, `last_page`, `total`) ; « populaires »
  = les plus aimés, puis les plus répondus, puis les plus récents.
- `GET /social/title-comments/{id}` : un commentaire, ceux auxquels il répond (`ancestors`, le
  premier d'abord, 20 au plus) et son titre (`title`) ; `GET /social/title-comments/{id}/replies?page=` :
  ses réponses, de la plus ancienne à la plus récente, 20 par page.
- `POST /social/titles/{type}/{id}/comments` (`body`, `contains_spoilers`, `parent_id` facultatif :
  une réponse, sur le même titre) ; `DELETE /social/title-comments/{id}` (son auteur seulement ; ses
  réponses partent avec lui, les plus profondes d'abord) ; `PUT|DELETE /social/title-comments/{id}/like`
  (`liked`, `likes_count`).
- Chaque commentaire : `author`, `body`, `contains_spoilers`, `created_at`, `likes_count`,
  `replies_count`, `liked` (par le profil actif), `is_mine`, `can_delete`, `title`.
- Mêmes règles que le reste du réseau (`Audience`) : compte privé (pour ses abonnés), blocage dans
  les deux sens, profil suspendu, commentaire masqué par la modération ; signalement :
  `POST /social/reports` avec `type: title_comment`.
- **Mentions** (demande du développeur, 02/12/2026) : « @lea » dans un commentaire (10 au plus,
  `TitleComments::mentions`, pas une adresse e-mail) notifie le membre (`title_comment_mention` ;
  push : « Max (@max) vous a mentionné dans un commentaire sur Dune : « … » », `/comments/{id}`),
  sauf l'auteur, qui a déjà une réponse ou un commentaire sur son avis, et un membre qui ne peut pas
  voir l'auteur (blocage, compte privé non suivi, suspension). Les applis proposent les comptes en
  tapant « @ » et montrent les mentions en couleur (un appui ouvre la page du membre).
- Notifications `title_comment_reply` (une réponse à mon commentaire) et `title_comment_like`,
  avec `title_comment` (`id` du fil à ouvrir, titre, début du texte) ; colonne
  `social_notifications.title_comment_id`, supprimée avec le commentaire. Push : « Léa (@lea) a
  répondu à votre commentaire sur Dune : « … » », chemin `/comments/{id}`.
- `comments_count` de `GET /social/titles/{type}/{id}` : tous les commentaires du titre, réponses
  comprises (« Commentaires » de la fiche). Export du compte : `title_comments`.

### « Commentaires et avis » : une note dans un commentaire (09/12/2026)

Demande du développeur : sur la fiche, « Commentaires » devient « Commentaires et avis » (plus de
page « Avis » dans l'appli). Un commentaire **sur le titre** (pas une réponse, pas un commentaire
d'avis : 422) peut porter une note facultative, `rating` (0,5 à 10 par demi-points, colonne
`title_comments.rating`, migration `add_rating_to_title_comments`), donnée dans la carte (`rating`,
null sans note). Elle devient aussi la note de l'avis de son auteur sur le titre
(`TmdbRatings::save`, texte de l'avis gardé), ce qui marque le titre vu. Liste
(`GET /social/titles/{type}/{id}/comments`) : `reviews=with` (seulement ceux qui ont une note, au
moins `min_rating`) ou `reviews=without` (seulement ceux qui n'en ont pas), rien : tous ; tri
`rating` (les mieux notés d'abord) ou `rating_asc` (les moins bien notés d'abord ; sans note à la
fin), en plus de `popular` et `recent`. L'appli demande `reviews=with` par défaut. **Ces avis
remplacent les anciens sur la page d'un profil** (même jour) : `GET /social/profiles/{pseudo}/title-reviews`
(ses commentaires notés sur un titre, les plus récents d'abord, 20 par page ; `TitleComments::reviewsOf`)
et leur nombre `title_reviews_count` sur sa page. **L'ancien système d'avis est remplacé** (même
jour, demande du développeur) : la migration `move_reviews_to_title_comments` a recopié chaque avis
d'un film ou d'une série en commentaire noté (son texte, peut-être vide, daté du jour de la note ;
relançable) ; une note seule, sans texte, est un avis (`body` facultatif avec `rating`).
**Un seul avis par membre et par titre** (demande du développeur, 09/12/2026) : un second commentaire
noté du même titre est refusé (422 « Vous avez déjà donné votre avis sur ce titre : modifiez-le. ») ;
`GET /social/titles/{type}/{id}/my-review` donne le mien (null sans avis) et
`PUT /social/title-comments/{id}` le modifie (son auteur seulement : `body`, `contains_spoilers`,
`rating` (null : plus d'avis), `remove_attachment`, `gif_id` ; nouveau texte retraduit). « Mes avis » (`GET /social/profiles/{pseudo}/title-reviews`) se filtre par `type`, `genre` (un nom de
`meta.genres`, les genres de tous ses avis), `min_rating` / `max_rating` (sur 10) et `year_from` /
`year_to` (année du titre), et se trie par `sort` : `recent` (défaut), `oldest`, `rating`, `rating_asc`,
`year`, `year_asc`, `comments`, `likes`, `views`. L'année et les genres viennent du cache de TMDb
(`title_comments.title_year`, `title_genres`), remplis à la lecture des avis d'un membre.
La migration
`keep_one_review_per_title` laisse sa note au plus récent de plusieurs avis d'un titre et supprime
les autres restés vides. Les notes
des épisodes restent dans `tmdb_ratings`. **Vues** (même jour, comme Twitter) : `views_count` d'un
commentaire, une de plus chaque fois qu'il est montré à un autre que son auteur (listes de
commentaires, réponses, avis d'un membre, son fil ; une seule requête par page). Tests :
`TitleCommentsTest.php`.

### Commentaires façon Bingers : avis, photos, GIF, traduction (01/12/2026)

Demande du développeur, d'après Bingers : « exactement le même système » pour les commentaires d'un
titre et ceux d'un avis.

- **Un seul système** : un commentaire d'avis est une ligne de `title_comments` avec
  `tmdb_rating_id` (le titre de l'avis gardé dans `media_type` / `tmdb_id`) ; il a des réponses, des
  J'aime, un fil (`GET /social/title-comments/{id}` donne aussi `review` : `id` et `author`). Les
  commentaires d'avis écrits avant ont été déplacés de `social_comments` par la migration
  `extend_title_comments` (notifications et signalements avec eux). Supprimer un avis supprime ses
  commentaires (clé étrangère) et leurs photos (`TmdbRatings::remove`).
- **Onglets « Tous » / « Abonnements »** : `filter=following` (les comptes suivis, et les miens).
- **Photo ou GIF** (un seul par commentaire ; le texte peut alors être vide) : `photo` en multipart
  (JPEG, PNG ou WebP, 8 Mo au plus ; `App\Services\Social\CommentPhotos` : sa forme gardée,
  1 600 pixels au plus sur le grand côté, réencodée sans métadonnées, nom aléatoire, servie
  publiquement par `GET /comment-photos/{nom}`, supprimée avec le commentaire, l'avis ou le compte),
  ou `gif_id` : un GIF de **GIPHY** cherché par l'API (`GET /social/gifs?q=&page=`, tendances sans
  `q`, 24 par page, `available` faux sans clé `GIPHY_API_KEY` ; `App\Services\Gifs\Giphy`, réponses
  gardées une heure, classement `GIPHY_RATING`, `pg-13` par défaut) : l'API redemande le GIF à
  GIPHY par son id et garde ses adresses, jamais une adresse envoyée par l'appli. Colonne
  `attachment` (JSON) ; carte : `attachment` = `{kind: photo|gif, url, width, height}`. Les applis
  affichent « Powered by GIPHY » là où on cherche (exigé par GIPHY). Une clé « beta » de GIPHY est
  limitée à 100 requêtes par heure : demander une clé de production avant la mise en ligne.
- **Traduction** (DeepL, clé `DEEPL_API_KEY` ; une clé gratuite finit par `:fx` et va sur
  api-free.deepl.com, 500 000 caractères par mois) : chaque commentaire avec du texte est envoyé
  **une fois** à DeepL après la réponse (`TitleComments::translate`) ; `language` = la langue
  détectée, `translation` = le texte en français, null pour un commentaire en français. Carte :
  `language` et `translation` seulement quand le commentaire a été traduit (« Traduit depuis
  l'anglais · Afficher l'original » dans les applis). Sans clé ou si DeepL ne répond pas : pas de
  traduction.
- **« Masquer le commentaire »** : `PUT|DELETE /social/title-comments/{id}/hide` (table
  `title_comment_hides`) : le profil ne le voit plus, ni ses réponses, dans les commentaires qu'il
  lit ; les autres le voient toujours.
- `share_url` de chaque commentaire : `VIXEO_APP_URL/comments/{id}` (« Partager le lien »).
- Notifications : `title_comment.attachment` (`photo` / `gif`) et `title_comment.review_id` ; le push
  d'un commentaire sans texte dit « Photo » ou « GIF ».

### Visionnages et bilan de l'année

`diary_entries` (`App\Services\Social\Diary`) : **écrit tout seul** quand un film ou une série
devient « vu » par la synchronisation (le lecteur à la fin, le bouton « Vu » ;
`ProfileSync::push`, après la transaction), daté du `watched_at` du changement ; un épisode vu
jusqu'au bout ou un nouveau visionnage s'ajoute par `POST /profiles/{id}/diary` (`item`, saison et
épisode facultatifs, `watched_at`), marqué `rewatch` quand le titre était déjà vu. Chaque entrée va
au fil et à l'« Activité » du profil, et aux « Statistiques » (durée et genres tirés de TMDb à
l'écriture). Plus de « Bilan de l'année » (`…/stats`, supprimé le 07/12/2026).

### Page d'un titre (`GET /social/titles/{type}/{id}`)

`friends` : les profils suivis qui l'ont vu ou noté (`rating` null s'ils l'ont seulement vu), notés
d'abord, et `friends_average` ; `reviews` : les 3 avis avec commentaire les plus aimés
(`reviews_count`) ; `comments_count` : les commentaires du titre (voir ci-dessus) ; `lists` : les listes qui l'ont, les plus aimées d'abord. Tous les avis :
`GET /social/titles/{type}/{id}/reviews?sort=popular|recent`.

### Goûts en commun et comptes à suivre

`App\Services\Social\Taste` : `compatibility` de `GET /social/profiles/{pseudo}` (`score` 0 à
100 : 100 − 20 × l'écart moyen des notes des films et séries notés par les deux, null en dessous de
5 titres communs ; `common`). `GET /social/suggestions` : suivis par mes abonnements, puis goûts
proches, puis **les mêmes films et séries vus ou aimés** (demande du développeur, 11/12/2026 : le
premier lancement de l'appli en propose avant toute note ; « 12 titres en commun »), puis les plus
suivis ; jamais ceux que je suis ou bloque ; avec la `reason` à afficher.

### Bloquer, masquer

`POST|DELETE /social/profiles/{pseudo}/block` : **partout** (table `direct_message_blocks`, la
même que la messagerie) : les abonnements dans les deux sens sont supprimés, ni l'un ni l'autre ne
voit, ne suit, n'aime, ne commente ni n'écrit à l'autre ; la page d'un membre qui m'a bloqué
répond 404, celle d'un membre que j'ai bloqué dit `is_blocked`. `POST|DELETE …/mute` (« Masquer »,
`profile_mutes`) : hors de mon fil seulement, toujours suivi, sans le lui dire. `GET
/social/hidden` : comptes bloqués et masqués (réglages de l'appli).

### Profil : note en fin de lecture, premier lancement

`PUT /profiles/{id}` : `rate_after_watching` (le lecteur propose de noter à la fin, vrai par
défaut) et `onboarded: true` (le premier lancement a été fait ou passé ; `onboarded` de la
réponse ; les profils existants le sont déjà, un nouveau non). Les applis changent la biographie,
les réseaux sociaux et le compte privé depuis leurs paramètres (`bio`, `social_links`,
`is_private`). « Mes 4 favoris » (`pinned_titles`, `pinned`) a été supprimé le 23/11/2026 (demande
du développeur, migration `drop_pinned_titles`).

### Partager dans un message

`POST /messages/{id}` accepte `share` = `{type: title|review|list|comment, id}` (« Recommander à un
ami » ; `comment` : « Envoyer à un ami » d'un commentaire, carte `comment_id`, `item_id`, titre,
affiche, extrait sans spoiler ou « Photo » / « GIF », auteur ; 01/12/2026), avec ou sans texte : ce que la conversation montre (titre, affiche, note, extrait sans
spoiler, auteur, couverture d'une liste) est gardé avec le message (`direct_messages.shared`,
`SharedCards`) ; l'expéditeur doit le voir (404 sinon).

## Données du compte

Les nouvelles tables sont supprimées avec le profil (clés étrangères `cascadeOnDelete`) et
figurent dans l'export (`AccountExport` : `username`, `bio`, `is_private`,
`show_in_search_engines`, `discoverable_by_contacts`, le numéro vérifié, `social_links`,
`following`, `followers`, `review_likes`, `notifications`, `lists`, `list_likes`, `comments`,
`diary`, `muted`, `reports`, `rate_after_watching`, `photo_url`, `cover`, `cover_url`). Les photos
et les couvertures de profil sont des fichiers : supprimés par `ProfilePhotos::forget` et
`ProfileCovers::forget` avant le profil ou le compte.

## Statistiques et personnalité

`GET /social/profiles/{pseudo}/statistics?period=&type=&year=` (`App\Services\Social\ProfileStatistics`,
demande du développeur, 07/12/2026 ; **page à part des applis** depuis le 16/12/2026, ouverte par
une carte de la page du profil) : **`period`** = `week` (cette semaine, depuis lundi), `month` (ce
mois-ci), `year` (cette année) ou `all` (de tout temps, par défaut), heure de Paris ; ou **`year`**
(une année passée) ; **`type`** = `movie` ou `tv` (films ou séries seulement ; par défaut les deux :
figures, genres, heures… ne comptent que ce type ; `styles`, eux, décrivent le spectateur sur tous
les types de la période). `timeline` : la période jour par jour (semaine : lundi à dimanche ; mois :
chaque jour) ou mois par mois (année, année passée ; de tout temps : les 12 derniers mois),
`timeline_unit` = `day` ou `month` ; `months` reste pour les anciennes applis. `figures` (titres, films, séries, épisodes, minutes, revus, avis,
commentaires, note moyenne, J'aime, « À voir », jours actifs, plus longue série de jours),
`genres` (8, avec leur part), `months` (12), `weekdays` (lundi d'abord), `hours` (heure de Paris ;
les entrées sans heure d'un import sont écartées), `decades`, `ratings` (répartition des notes 1 à
10), `top_shows`, `best_rated` et **`personality`** : le trait qui ressort le plus (`key`, `name`,
`emoji`, `description` : « Oiseau de nuit », « Binge-watcheur », « Cinéphile », « Accro aux
séries », « Critique », « Exigeant », « Enthousiaste », « Explorateur », « Fan de drame »,
« Nostalgique », « Fidèle », « Assidu », « Collectionneur »…) et jusqu'à 4 autres (`traits`) ;
null sous 5 entrées. Visible comme le reste du profil (compte privé : abonnés seulement).

**`styles`** (demande du développeur, 07/12/2026, comme Bingers ; ce que montrent les applis à la
place de `personality`, `App\Services\Social\ViewerStyles`) : les styles du spectateur, chacun avec
**où il se place parmi les spectateurs de Vixeo** (`top_percent` : 1 à 100, « Top 3 % des
utilisateurs de Vixeo »), le mieux placé d'abord, 8 au plus, rien sous 5 entrées : « Cinéphile »
(plus de films que de séries ; comparé : films vus), « Sériephile » (épisodes), « Binge-watcheur »
(épisodes en un jour), « Marathonien » (minutes), « Oiseau de nuit », « Lève-tôt », « Spectateur
du week-end » (part des visionnages), « Critique » (avis), « Explorateur » (genres), « Fan de
drame » (part du genre préféré, seulement pour un genre sans style à lui), « Nostalgique » (titres
d'avant 2000), « Fidèle » (revus), et **un style par genre** (demande du développeur, 07/12/2026 :
`genre_horror` « Amateur de frissons » 👻, `genre_comedy` « Bon public », `genre_action`,
`genre_scifi`, `genre_fantasy`, `genre_animation`, `genre_drama`, `genre_thriller`, `genre_crime`,
`genre_mystery`, `genre_romance`, `genre_documentary`, `genre_history`, `genre_adventure`,
`genre_family`, `genre_music`, `genre_western`, `genre_reality` : `ViewerStyles::GENRES`) quand
le genre fait au moins 20 % des visionnages et 5 entrées, comparé sur le nombre de ses entrées ;
10 styles au plus. La
comparaison porte sur tous les profils d'au moins 5 entrées de la même période, lus en une passe
du journal et gardés 3 h en cache.

Plus de **« Bilan de l'année »** (`GET /social/profiles/{pseudo}/stats` supprimé, demande du
développeur, 07/12/2026) : les applis le remplacent par l'onglet « Statistiques ».

## Vu par tes amis (accueil)

`GET /social/friends/watched?type=movie|tv&page=` : les films ou les séries que les comptes suivis
ont vus ces 180 derniers jours, ceux qu'ont vus le plus d'amis d'abord, puis les plus récents ;
20 par page, avec résumé et notes comme toute liste de titres ; `meta.friends` : combien d'amis
par titre (`movie:550`) ; `meta.watched_by` : qui l'a vu, le plus récent d'abord, 3 au plus
(identité du profil : leurs avatars sous l'affiche, demande du développeur, 15/12/2026). Rangées « Films vus par tes amis » et « Séries vues par tes amis » de
l'accueil des applis. Filtres et tri des autres « Voir tout » (`genre`, années, note, votants, `sort` sans `relevance` ; demande du développeur, 10/12/2026) : les 200 titres vus par le plus d'amis sont alors filtrés et triés, puis rendus 20 par 20.


## Trier les listes

`GET /social/lists` (mes listes) et `GET /social/profiles/{pseudo}/lists` acceptent `sort` (demande du
développeur, 09/12/2026) : `recent` (modifiées récemment, défaut), `oldest` (créées en premier), `title`
(A à Z), `items` (le plus de titres), `likes`, `comments`.
