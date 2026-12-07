# Importer l'historique d'une autre appli

« Paramètres » → « Importer mes données » dans les applis (demande du développeur, 07/12/2026,
comme Bingers) : l'utilisateur exporte ses données depuis l'autre appli (les applis Vixeo
expliquent comment, appli par appli), puis envoie le fichier obtenu. Vixeo le lit et retrouve
chaque titre sur TMDb, sans autre action.

## API

Avec un compte (`auth:sanctum`, profil résolu) :

- `POST /api/v1/me/imports` (multipart) : `source` (`letterboxd`, `trakt`, `tvtime`, `simkl`,
  `betaseries`, `refract`, `imdb`, `other`) et `file` (ZIP, CSV, TSV ou JSON, 100 Mo au plus).
  Réponse 202 : l'import attend (`pending`). 409 si un import du profil attend ou tourne déjà.
- `GET /api/v1/me/imports/{id}` : où en est l'import (`pending`, `running`, `done`, `failed`),
  `counts` (lignes lues, titres trouvés et non trouvés, vus, épisodes, notes, « À voir », J'aime) et
  `error` en français.
- `GET /api/v1/me/imports` : les 10 derniers imports.

Le fichier est gardé sur le disque privé (`storage/app/private/imports`) jusqu'à son import, puis
supprimé (réussi ou non).

## Traitement

`php artisan vixeo:imports` (planifiée chaque minute, un import à la fois ; `--all` : tous ceux qui
attendent) prend l'import le plus ancien qui attend (`App\Services\Imports\Importer`) :

1. `ImportReader` lit le fichier : ZIP (ses CSV, TSV et JSON ; ceux des dossiers `lists/`,
   `deleted/`, `orphaned/` de Letterboxd sont ignorés), CSV (séparateur `,`, `;` ou tabulation
   détecté) ou JSON (objets de Trakt `{"movie": …}`, `{"show": …, "seasons": …}`,
   `{"episode": …}`, de Simkl `{"movies": […], "shows": […]}`, ou objets simples). Les colonnes
   sont reconnues par leur nom, quelle que soit l'appli : identifiants (TMDb, IMDb `tt…`,
   TheTVDB), titre, année, type, saison et épisode, note, date, statut (« plan to watch » → « À
   voir », « completed » → vu, abandonné → ignoré), critique. Le nom du fichier aide aussi :
   `watchlist` → « À voir », `ratings` / `reviews` → notes, `likes` → J'aime, `watched` /
   `history` / `diary` → vus. Notes sur 5 (Letterboxd, BetaSeries, Refract, étoiles « ★★★½ »)
   doublées ; 20 000 enregistrements au plus.
2. `TitleMatcher` retrouve chaque titre : l'identifiant TMDb donné, sinon `find` de TMDb par
   l'identifiant IMDb ou TheTVDB (un épisode donne sa série), sinon une recherche du titre (avec
   l'année, puis sans), le meilleur résultat d'après le nom et l'année. Chaque identité n'est
   cherchée qu'une fois ; les réponses de TMDb sont en cache.
3. Écriture, comme le ferait l'appli : vus, « À voir » et J'aime par `ProfileSync` (la date de
   l'autre appli, sinon maintenant ; par lots de 500), épisodes vus (synchro + journal, pour les
   statistiques), notes et critiques par `TmdbRatings`. **Rien ne va au fil des abonnés**
   (`Activities::quietly`) : un vieil historique n'est pas une nouvelle.

## Ce que donne chaque appli

| Appli | Fichier | Contenu lu |
| --- | --- | --- |
| Letterboxd | ZIP de « Settings → Data → Export your data » | `watched.csv`, `diary.csv`, `ratings.csv`, `reviews.csv` (critique), `watchlist.csv`, `likes/films.csv` |
| Trakt | ZIP ou JSON de « Settings → Data → Export » | `watched-*.json`, `history*.json`, `ratings-*.json`, `watchlist-*.json` |
| TV Time | ZIP de la demande de données (RGPD) | `seen_episode.csv` et suivis (identifiants TheTVDB) |
| Simkl | CSV ou JSON de « Settings → Data → Export » | statut, notes, identifiants TMDb / IMDb |
| BetaSeries | CSV ou JSON de l'export du compte | séries et films, statut, notes |
| Refract | CSV ou JSON exporté depuis l'appli | titres vus, notes |
| IMDb | `ratings.csv` / `watchlist.csv` | notes sur 10, liste |
| Autre | tout CSV ou JSON | colonnes reconnues par leur nom |

Tests : `tests/Feature/Api/V1/ImportsAndStatisticsTest.php`.
