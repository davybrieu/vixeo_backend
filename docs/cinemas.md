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
traitement est protégé contre les exécutions concurrentes et peut être relancé sans créer de
doublons.

Le client respecte la limite documentée de MesSéances (environ une requête par seconde), traite
les réponses HTTP 429 avec `Retry-After`, et regroupe les cinémas par lots de 100 maximum pour
`/api/v1/timeline`. Les dates de requête sont des dates locales de Paris ; les timestamps des
séances sont convertis en heure `Europe/Paris` avant stockage dans le read model Vixeo.

La synchronisation importe :
1. l'annuaire `GET /theaters` ;
2. les séances quotidiennes `GET /timeline?date=...&theaters=...` ;
3. les métadonnées des films via `GET /movies`, afin de récupérer notamment les identifiants
   TMDb confirmés, les genres, la date de sortie et les affiches.

Les identifiants de cinéma, de film et de séance sont dérivés des identifiants/ slugs stables de
MesSéances. Les données sont enregistrées par upsert. Une absence dans une réponse n'entraîne
jamais la suppression d'une séance : seules les séances dont l'heure est passée sont nettoyées.
Cela évite de supprimer des séances en cas de réponse partielle ou d'indisponibilité.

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

- `GET /api/v1/cinemas/nearby?lat=&lng=&date=&page=` : cinémas dans le rayon demandé, triés par
  distance, avec films et séances du jour.
- `GET /api/v1/cinemas/places?q=` : recherche de villes et d'adresses via la Géoplateforme IGN.

`logo_url` contient directement l'URL Google S2 Favicon construite avec le domaine du site du cinéma. Le domaine provient du champ website de MesSéances ; s'il manque, il est extrait de la première URL de réservation d'une séance. Aucun logo n'est téléchargé ni stocké par Vixeo. Si aucun domaine n'est disponible, `logo_url` vaut `null`.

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
