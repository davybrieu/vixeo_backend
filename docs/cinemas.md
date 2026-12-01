# Séances de cinéma (« Sorties »)

Demande du développeur (30/11/2026) : la page « Sorties » de l'appli montre les cinémas les plus
proches d'un lieu, leurs films et leurs séances du jour, avec la version (VF, VO, VOST…). Les
séances viennent d'[API Cinéma](https://api-cinema.com) : l'API Vixeo en garde une copie, mise à
jour toutes les 30 minutes, et les applis ne parlent jamais à API Cinéma (la clé reste sur le
serveur).

## Configuration

| Variable | Rôle | Par défaut |
| --- | --- | --- |
| `API_CINEMA_KEY` | clé d'API Cinéma (`ac_…`), envoyée en `Authorization: Bearer` | vide : pas de synchronisation |
| `API_CINEMA_SCOPE` | `nearby` : les séances autour des lieux regardés dans les applis ; `country` : toutes les séances du pays (offre Pro au moins) | `nearby` |
| `API_CINEMA_RADIUS_KM` | `nearby` : rayon demandé autour de chaque lieu (au-delà de 10 km : offre Pro), et distance par défaut de `/cinemas/nearby` | `10` |
| `API_CINEMA_REFRESH_HOURS` | `nearby` : un lieu est recopié après ce nombre d'heures | `12` |
| `API_CINEMA_COUNTRY` | pays des cinémas et des séances (`country`) | `FR` |
| `API_CINEMA_DAILY_REQUESTS` | requêtes au plus par jour (heure de Paris), en plus du quota de la semaine | `100` |
| `API_CINEMA_DAYS` | jours de séances copiés, à partir de maintenant | `7` |

Sans clé, la tâche ne fait que nettoyer les anciennes séances et la page de l'appli dit que les
séances ne sont pas encore disponibles (`meta.available` faux).

## Synchronisation : `cinemas:sync`

Planifiée **toutes les 30 minutes** (`routes/console.php`, sans chevauchement), et lancée aussi
juste après la réponse quand une appli regarde un lieu jamais copié (`App\Jobs\SyncCinemas`) ;
une seule passe à la fois (verrou `cinemas-sync`). À la main :

```bash
php artisan cinemas:sync                 # les requêtes gagnées
php artisan cinemas:sync --requests=3    # au plus 3 requêtes
php artisan cinemas:sync --full          # recommencer les parcours des séances
php artisan cinemas:sync --status        # où en est la copie, sans aucune requête
```

`--status` affiche la clé et la portée, les requêtes du jour, le quota de la semaine et sa remise à
zéro, le crédit gagné, la pause après un `429`, **la dernière requête et la dernière erreur d'API
Cinéma** (code et message), puis chaque lieu regardé : ses cinémas copiés, ses séances à venir et
sa copie (en cours, jamais faite, faite le…). À lancer d'abord quand l'appli reste sur « Recherche
des séances ».

Chaque passe (`App\Services\Cinemas\ShowtimeSync`) **nettoie** d'abord : séances d'avant
aujourd'hui (minuit, heure de Paris) supprimées, puis les films qu'aucune séance ne montre plus
(inchangés depuis 7 jours). Ensuite, selon `API_CINEMA_SCOPE` :

### `nearby` (par défaut) : autour des lieux regardés

L'offre gratuite d'API Cinéma (100 requêtes par **semaine**, 50 séances par page) ne peut pas
copier toute la France (plus de 1 500 requêtes par semaine). La tâche copie donc **les séances
autour des lieux regardés dans les applis** : chaque appel de `/cinemas/nearby` note le lieu
(`App\Services\Cinemas\CinemaAreas`, table `cinema_areas`), arrondi sur une grille d'environ
2 km (deux appels à une rue d'écart partagent le même lieu) et **sans lien avec le compte**. Les
lieux regardés ces 14 derniers jours sont copiés l'un après l'autre (d'abord le parcours en cours,
puis les lieux jamais copiés, puis ceux copiés il y a le plus longtemps, après
`API_CINEMA_REFRESH_HOURS`) :

1. **ses cinémas** (`GET /cinemas?near=lat,lng&radius_km=10`) : nom, adresse, coordonnées, site…,
   relus chaque semaine ;
2. **ses séances** (`GET /showtimes?near=…&radius_km=10&from=…&to=…`, par curseur gardé d'une
   passe à l'autre), **à partir de maintenant** (`from=2026-11-30T21:15`, heure des cinémas :
   aucune requête pour des séances passées) jusqu'à la fin des `API_CINEMA_DAYS` jours : nouvelles
   séances **ajoutées**, séances connues **mises à jour** ; à la fin du parcours, les séances de
   ses cinémas et de ces jours qu'il n'a pas vues sont **supprimées** (annulées ou retirées ;
   seulement les cinémas à 9,5 km au plus, ceux du bord pouvant être de l'autre côté pour API
   Cinéma).

Ordre de grandeur : une ville moyenne (une dizaine de cinémas dans 10 km) demande 20 à 40
requêtes par parcours de 7 jours en gratuit. Le centre de Paris (une centaine de cinémas) ne tient
pas dans l'offre gratuite : réduire `API_CINEMA_DAYS`, ou passer à une offre supérieure.

### `country` : tout le pays

Le catalogue des cinémas (`GET /cinemas`, par pages) relu chaque semaine, puis un **parcours
complet** des séances du pays, à partir de maintenant jusqu'à la fin des `API_CINEMA_DAYS` jours,
terminé de la même façon ; puis des **parcours des changements** (`updated_since` = `syncedAt` du
parcours précédent : ce qui a changé, séances retirées comprises, `removedAt`). API Cinéma garde
les retraits 30 jours : un point de reprise plus ancien repart sur un parcours complet.
**`updated_since` demande l'offre Pro** pour un compte ouvert depuis le 16/11/2026 : sur un refus
(`403 plan_required`), la tâche s'en passe et ne fait plus que des parcours complets. Environ
1 750 requêtes par parcours en gratuit (50 par page), 175 en Pro (500), 88 en Business (1 000) :
**offre Pro au moins**.

Les parcours sont numérotés par un seul compteur (`walks`) : la colonne `walk` d'une séance dit
quel parcours l'a vue en dernier.

### Budget de requêtes

Tout appel passe par `App\Services\Cinemas\ApiCinema`, qui compte les requêtes (table
`api_cinema_states`, clé `budget`) et les fait **gagner au fil du temps** : ce qui reste de la
semaine (`X-Weekly-Quota-Remaining`, jusqu'à `X-Weekly-Quota-Reset`, **un nombre de secondes**
jusqu'au lundi 00:00 UTC), ou, avant la première réponse d'API Cinéma, ce qui reste de
`API_CINEMA_DAILY_REQUESTS` aujourd'hui, est réparti également jusque-là ; ce qu'une passe n'utilise
pas est gardé pour une suivante, jamais plus que ce qui reste. **Un lieu jamais copié** (quelqu'un
attend ses séances) a droit à **tout ce qui reste** de la semaine, d'un coup : sinon, avec
quelques requêtes pour plusieurs jours, sa première copie avançait d'une ou deux pages par jour. Le
crédit gagné ne change pas (jamais sous 0) : le reste de la semaine est de nouveau réparti.
Une première passe a droit à 5 requêtes. Après un `429` (quota par minute ou de la semaine), plus
rien avant son `Retry-After`.

Chaque page demande 1 000 éléments ; API Cinéma la ramène sans erreur au maximum de l'offre (50 en
gratuit, 100 Starter, 500 Pro, 1 000 Business).

## Tables

- `cinemas` : identifiant d'API Cinéma, nom, adresse, ville, code postal, `lat` / `lng`, site,
  billetterie, nombre de salles, art et essai, logo (`logo_path`, `logo_checked_at`) ;
- `cinema_movies` : titre, titre original, année, durée, réalisation, affiche, genres, âge
  minimum, `tmdb_id` (la fiche Vixeo du film) ;
- `cinema_showtimes` : cinéma, film, **`starts_at` à l'heure du cinéma** (comme API Cinéma),
  `version` (`VF`, `VO`, `VOST`, `VFST`, `DUB`, `UNKNOWN`), langues de l'audio et des
  sous-titres, `format` (`2D`, `3D`, `IMAX`, `4DX`, `DOLBY`…), salle, lien de réservation,
  `walk` (le parcours qui l'a vue en dernier) ;
- `cinema_areas` : les lieux regardés (`nearby`) : point de la grille, dernier regard, cinémas
  relus, parcours en cours (numéro, jours, curseur), dernière copie ;
- `api_cinema_states` : points de reprise (`country`), compteur des parcours et budget.

## Routes de l'API

Avec un compte (`auth:sanctum`) :

- `GET /cinemas/nearby?lat=&lng=&radius_km=10&date=2026-11-30&page=1` : les cinémas à
  `radius_km` au plus (par défaut le rayon copié, 10 ; 20 en `country` ; 100 au plus) qui ont des
  séances ce jour-là, **le plus
  proche d'abord, 20 par page** ; chacun avec `distance_km`, `logo_url` (ou null) et ses films
  (dans l'ordre de leur première séance), chaque film avec ses séances (`time` « 20:30 »,
  `starts_at`, `version`, langues, `format`, `is_3d`, `room`, `booking_url`). Aujourd'hui :
  seulement les séances à venir. Le lieu est noté pour être copié (`nearby`). `meta` : `page`,
  `total_pages`, `total_results`, `date`, `radius_km`, `synced_at` (dernière copie de ce lieu),
  `available`, `syncing` (ce lieu est copié pour la première fois : revenir dans quelques
  minutes).
- `GET /cinemas/places?q=` (3 caractères au moins) : villes et adresses de France pour choisir
  le lieu dans l'appli (`label`, `city`, `postcode`, `context`, `type`, `lat`, `lng`), par la
  [Géoplateforme de l'IGN](https://geoservices.ign.fr/documentation/services/services-geoplateforme/geocodage)
  (sans clé, réponses gardées un jour) ; service en panne : 503 « La recherche d’adresse est
  indisponible pour le moment. ».

Sans connexion :

- `GET /cinema-logos/{cinema}` : le logo d'un cinéma. API Cinéma n'en donne pas : c'est l'icône
  du site du cinéma (celle de la chaîne pour un Pathé, un UGC, un CGR…), demandée une fois à un
  service d'icônes (`services.api_cinema.logo_service`, jamais au site lui-même), gardée sur le
  disque privé et servie avec un cache d'une semaine. Une icône trop petite (le globe « pas
  d'icône ») ou absente : 404, cherchée de nouveau après 30 jours ; l'appli écrit alors les
  initiales du cinéma.

L'ancienne route des sorties de la semaine (`/catalog/releases`, `docs/sorties.md`) reste pour les
applis déjà installées.

Tests : `tests/Feature/Api/V1/CinemasTest.php` (API Cinéma, la Géoplateforme et le service
d'icônes simulés par `Http::fake`).
