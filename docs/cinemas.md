# Séances de cinéma (« Sorties »)

La page Flutter « Sorties » affiche les cinémas proches du lieu sélectionné et les séances
disponibles pour le jour choisi. Les données proviennent de l'API JSON publique de
[MesSéances](https://messeances.fr/agents), puis sont copiées dans la base Vixeo. Les applications
ne communiquent jamais directement avec MesSéances.

## Source et configuration

L'API MesSéances est en lecture seule et ne demande pas de clé.

| Variable | Rôle | Par défaut |
| --- | --- | --- |
| `MESSEANCES_BASE_URL` | URL de base de l'API JSON | `https://messeances.fr/api/v1` |

## Synchronisation

Commande manuelle :

```bash
php artisan cinemas:sync-messeances
php artisan cinemas:sync-messeances --days=3
```

Le scheduler lance une synchronisation des sept prochains jours toutes les 30 minutes. Le
traitement est protégé contre les exécutions concurrentes (verrou du cache : une passe en cours
fait répondre « Une autre synchronisation est en cours. ») et peut être relancé sans créer de
doublons.

Le client (`MesSeancesClient`) respecte la limite documentée de MesSéances (environ une requête
par seconde : les appels sont espacés d'une seconde), traite les réponses HTTP 429 avec
`Retry-After` (4 fois au plus) et s'annonce avec l'agent `Vixeo`. Les dates de requête sont des
dates locales de Paris ; les horaires UTC des séances sont convertis en heure `Europe/Paris`
avant stockage.

Une passe (`MesSeancesSync`) :
1. lit l'annuaire `GET /theaters` (upsert ; le site n'est jamais effacé) ;
2. par lot de 100 cinémas, lit **une seule fois** le catalogue des films de toute la période
   (`GET /movies?date=…&date_to=…&theaters=…&facets=none`, pages de 100) : identifiants TMDb
   confirmés, genres, dates de sortie, affiches ;
3. puis une `GET /timeline?date=…&theaters=…` par jour, **seulement pour les jours où un cinéma du
   lot a des séances** (`available_dates` de l'annuaire ; un cinéma qui ne les donne pas fait
   toujours demander le jour).

Une timeline qui répond est l'état complet de ce jour pour le lot : les séances qu'elle ne donne
plus (annulées) sont supprimées. Un jour en échec (erreur réseau, 5xx) garde ses séances jusqu'à
la passe suivante ; un lot dont le catalogue des films échoue est passé. Les séances passées sont
nettoyées à chaque passe.

## Données stockées

- `cinemas` : identifiant MesSéances, slug, nom, adresse, ville, code postal, coordonnées,
  informations de localisation et domaine du site officiel (ou domaine de réservation en secours).
- `cinema_movies` : slug MesSéances, titre, titre original, durée, affiche, genres et identifiant
  TMDb lorsqu'il est confirmé dans le catalogue.
- `cinema_showtimes` : identifiant externe stable, cinéma, film, heure locale de Paris, langue,
  format, salle et lien de réservation.

TMDb reste utilisé pour les fiches détaillées des films et le reste du catalogue Vixeo. Il ne
sert plus à générer le calendrier des sorties hebdomadaires.

## API Vixeo

Avec un compte (`auth:sanctum`) :

- `GET /api/v1/cinemas/nearby?lat=&lng=&date=&page=&radius_km=&genre=&cinemas=&tmdb_id=` : cinémas dans
  le rayon demandé (20 km par défaut, 100 au plus), triés par distance, 20 par page, avec films
  et séances du jour (aujourd'hui : à partir de maintenant). Filtres facultatifs : `genre` (les
  films de ce genre et les cinémas qui en passent un) et `cinemas` (identifiants séparés par des
  virgules, 50 au plus) et `tmdb_id` (un seul film et les cinémas qui le passent : section « Au
  cinéma » de la fiche d'un film dans les applis, demande du développeur, 09/12/2026 ; `meta.dates` :
  les jours, d'aujourd'hui aux 6 suivants, où ce film passe dans le rayon). `meta` : `genres` (genres des films du rayon ce jour-là, quels que soient
  les filtres, page 1 seulement, sinon `null`), `synced_at` (ISO 8601, dernière copie),
  `available`, `syncing` (toujours faux, gardé pour les anciennes applis).
- `GET /api/v1/cinemas/nearby/movies?lat=&lng=&radius_km=` : les films passés dans le rayon de
  maintenant à la fin de la semaine (aujourd'hui et les 6 jours suivants, pas seulement aujourd'hui :
  demande du développeur, 09/12/2026) que le catalogue connaît (`tmdb_id`), ceux de plus de cinémas d'abord, puis de plus de
  séances (40 au plus ; `cinemas_count`, `showtimes_count`, `next_showtime` : la prochaine séance,
  heure de Paris, `2026-12-10T20:30`, écrite sous la carte par les applis) : rangée « Au cinéma près de chez
  vous » de l'accueil des applis (demande du développeur, 09/12/2026), qui demande ensuite leurs
  cartes à `/catalog/titles`.
- `GET /api/v1/cinemas/places?q=` : recherche de villes et d'adresses via la Géoplateforme IGN.

`logo_url` contient directement l'URL Google S2 Favicon construite avec le domaine du site du
cinéma (`App\Support\CinemaWebsite`). MesSéances ne donne pas de site : le domaine est celui de la
première URL de réservation d'une séance (jamais un domaine de chaîne deviné). Aucun logo n'est téléchargé ni stocké par Vixeo. Si aucun domaine n'est disponible, `logo_url` vaut `null`.

## Ancien système

Le calendrier TMDb `/catalog/releases`, `WeeklyReleases` et la commande
`vixeo:releases-sync` ont été supprimés. L'endpoint ne doit pas être réintroduit en compatibilité.
Les tables techniques `api_cinema_states` et `cinema_areas` sont supprimées par une migration
progressive ; les tables du read model cinéma sont conservées et réutilisées.

## Limite de source

L'API MesSéances est publique et en lecture seule. Avant toute exploitation commerciale, Vixeo
doit disposer de l'autorisation de réutilisation applicable. Les valeurs d'énumération inconnues
(langue ou format) doivent être conservées comme valeurs valides ou ramenées à `UNKNOWN` sans
faire échouer la synchronisation.

## Logos des cinémas

Le backend conserve uniquement le domaine fourni par MesSéances. En son absence, il utilise le domaine d'une URL `booking_url` d'une séance du cinéma. Il ne déduit jamais de domaine à partir du nom de l'enseigne. L'API renvoie `https://www.google.com/s2/favicons?domain={host}&sz=128` dans `logo_url`. Les fichiers favicon ne sont jamais téléchargés ou enregistrés par Vixeo.
