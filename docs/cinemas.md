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
| `API_CINEMA_COUNTRY` | pays des cinémas et des séances | `FR` |
| `API_CINEMA_DAILY_REQUESTS` | requêtes au plus par jour (heure de Paris) | `100` |
| `API_CINEMA_DAYS` | jours de séances copiés, à partir d'aujourd'hui | `7` |

Sans clé, la tâche ne fait que nettoyer les anciennes séances et la page de l'appli dit que les
séances ne sont pas encore disponibles (`meta.available` faux).

## Synchronisation : `cinemas:sync`

Planifiée **toutes les 30 minutes** (`routes/console.php`, sans chevauchement). Aussi à la main :

```bash
php artisan cinemas:sync                 # la part de budget de cette passe
php artisan cinemas:sync --requests=20   # au plus 20 requêtes
php artisan cinemas:sync --full          # recommencer un parcours complet des séances
```

Chaque passe (`App\Services\Cinemas\ShowtimeSync`) :

1. **nettoie** : séances d'avant aujourd'hui (minuit, heure de Paris) supprimées, puis les films
   qu'aucune séance ne montre plus (inchangés depuis 7 jours) ;
2. **cinémas** (`GET /cinemas`, par pages, la position gardée d'une passe à l'autre) : nom,
   adresse, coordonnées, site, salles… parcourus de nouveau **chaque semaine** ;
3. **séances** (`GET /showtimes?include=movie,cinema`, par curseur, gardé d'une passe à l'autre) :
   - **parcours complet** des `API_CINEMA_DAYS` prochains jours : nouvelles séances **ajoutées**,
     séances connues **mises à jour** (heure, salle, version… : écritures par l'identifiant
     d'API Cinéma, une page lue deux fois ne change rien) ; à la fin du parcours, les séances de
     ces jours qu'il n'a pas vues sont **supprimées** (annulées ou retirées par le cinéma) ;
   - puis **parcours des changements** (`updated_since` = `syncedAt` du parcours précédent) :
     seulement ce qui a changé, séances retirées comprises (`removedAt` : supprimées tout de
     suite). API Cinéma garde les retraits 30 jours : un point de reprise plus ancien repart sur
     un parcours complet. **`updated_since` demande l'offre Pro** pour un compte ouvert depuis le
     16/11/2026 : sur un refus (`403 plan_required`), la tâche s'en passe et ne fait plus que des
     parcours complets.

### Budget de requêtes

Tout appel passe par `App\Services\Cinemas\ApiCinema`, qui compte les requêtes (table
`api_cinema_states`) :

- **`API_CINEMA_DAILY_REQUESTS` par jour au plus**, répartis également entre les passes qui
  restent dans la journée (48 passes par jour : 2 ou 3 requêtes par passe avec 100 par jour) ;
- jamais plus que ce qu'API Cinéma dit rester **cette semaine** (`X-Weekly-Quota-Remaining`,
  réparti jusqu'à `X-Weekly-Quota-Reset`) ;
- après un `429` (quota par minute ou de la semaine), plus rien avant son `Retry-After`.

Chaque page demande 1 000 séances ; API Cinéma la ramène sans erreur au maximum de l'offre
(50 en gratuit, 100 Starter, 500 Pro, 1 000 Business). **Ordre de grandeur pour la France** :
environ 2 000 cinémas et plus de 200 000 séances sur 7 jours, soit environ 4 400 requêtes par
parcours complet en gratuit (50 par page), 440 en Pro et 220 en Business. Avec 100 requêtes par
jour, seule l'offre Business (et Pro, plus lentement) peut tout copier ; en gratuit (100 requêtes
par **semaine** d'après le site), il faut réduire `API_CINEMA_DAYS` ou le pays.

## Tables

- `cinemas` : identifiant d'API Cinéma, nom, adresse, ville, code postal, `lat` / `lng`, site,
  billetterie, nombre de salles, art et essai, logo (`logo_path`, `logo_checked_at`) ;
- `cinema_movies` : titre, titre original, année, durée, réalisation, affiche, genres, âge
  minimum, `tmdb_id` (la fiche Vixeo du film) ;
- `cinema_showtimes` : cinéma, film, **`starts_at` à l'heure du cinéma** (comme API Cinéma),
  `version` (`VF`, `VO`, `VOST`, `VFST`, `DUB`, `UNKNOWN`), langues de l'audio et des
  sous-titres, `format` (`2D`, `3D`, `IMAX`, `4DX`, `DOLBY`…), salle, lien de réservation,
  `walk` (le parcours qui l'a vue en dernier) ;
- `api_cinema_states` : points de reprise et budget.

## Routes de l'API

Avec un compte (`auth:sanctum`) :

- `GET /cinemas/nearby?lat=&lng=&radius_km=20&date=2026-11-30&page=1` : les cinémas à
  `radius_km` au plus (20 par défaut, 100 au plus) qui ont des séances ce jour-là, **le plus
  proche d'abord, 20 par page** ; chacun avec `distance_km`, `logo_url` (ou null) et ses films
  (dans l'ordre de leur première séance), chaque film avec ses séances (`time` « 20:30 »,
  `starts_at`, `version`, langues, `format`, `is_3d`, `room`, `booking_url`). Aujourd'hui :
  seulement les séances à venir. `meta` : `page`, `total_pages`, `total_results`, `date`,
  `radius_km`, `synced_at` (dernière mise à jour), `available`.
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
