## Vixeo — API Laravel

Ce dépôt contient exclusivement l'API REST de Vixeo (Laravel, PHP 8.3+), exposée sous `/api/v1`.
L'application Flutter (Android, Android TV, Windows et Web) est maintenue séparément dans
[`vixeo_frontend`](https://github.com/davybrieu/vixeo_frontend). Le frontend Web est publié depuis
la branche `web-dist` de ce dépôt frontend ; il n'est pas servi par Laravel.

## Démarrage

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve                 # API sur http://localhost:8000/api/v1
```

En local, `APP_URL` et `API_URL` pointent vers l'API locale. En production, les deux pointent vers
`https://api.vixeo.app`. `VIXEO_APP_URL=https://vixeo.app` sert uniquement à construire les
liens publics de profils qui ouvrent l'application Flutter.


- Tests : `./vendor/bin/pest`
- Formatage : `./vendor/bin/pint`
- Spec OpenAPI : `composer openapi` → [`docs/openapi.json`](docs/openapi.json)
  (doc interactive sur `/docs/api` en environnement local)

## Endpoints v1

Authentification par jeton Bearer (`Authorization: Bearer <token>`).

| Méthode | Route | Description |
| - | - | - |
| POST | `/api/v1/auth/email/code` · `/auth/email/verify` | Connexion par code à six chiffres envoyé par e-mail (voir [`docs/compte.md`](docs/compte.md)) |
| POST | `/api/v1/auth/register/profile` | Créer le compte et son profil après la vérification de l'adresse |
| GET / POST | `/api/v1/auth/social…` | « Continuer avec Google / Apple » (voir [`docs/connexion-sociale.md`](docs/connexion-sociale.md)) |
| POST | `/api/v1/me/email` · `/auth/email/token` | Changer d'adresse e-mail (lien de confirmation, PKCE) |
| POST | `/api/v1/auth/logout` | Révoquer le jeton courant |
| GET | `/api/v1/me` | Utilisateur connecté |
| GET / DELETE | `/api/v1/me/devices` · `/me/devices/{id}` | Appareils connectés, en déconnecter un (jetons valables 180 jours) |
| POST | `/api/v1/me/export` | Recevoir ses données par e-mail (JSON) |
| POST | `/api/v1/me/delete` | Supprimer le compte et toutes ses données |
| GET | `/api/v1/app/update` | L'appli Android / Windows / iOS est-elle à jour ? (voir [`docs/mise-a-jour.md`](docs/mise-a-jour.md)) |
| POST | `/api/v1/auth/device` · `/auth/device/token` | Connexion d'une TV par code (voir [`docs/connexion-tv.md`](docs/connexion-tv.md)) |
| POST | `/api/v1/auth/device/lookup` · `/auth/device/approve` | Valider le code d'une TV depuis un appareil connecté |
| GET / POST | `/api/v1/profiles` | Lire le profil unique du compte / créer le profil initial |
| GET / PATCH | `/api/v1/profiles/{id}` | Lire / modifier le profil unique du compte |
| GET | `/api/v1/avatars` | Avatars de profil, regroupés par licence |

### Synchronisation du compte

Favoris, progression et contenus vus, entre les appareils du compte : voir
[`docs/synchronisation.md`](docs/synchronisation.md).

| Méthode | Route | Description |
| - | - | - |
| GET | `/api/v1/profiles/{id}/sync?cursor=` | Recevoir les changements depuis `cursor` |
| POST | `/api/v1/profiles/{id}/sync` | Envoyer des changements (500 max) |

### Catalogue (métadonnées TMDb, mises en cache)

| Méthode | Route | Description |
| - | - | - |
| GET | `/api/v1/catalog/home?type=` | Accueil : carrousel + rangées (`movie`, `tv` ou les deux) |
| GET | `/api/v1/catalog/releases?from=&to=&type=` | Sorties de la semaine : films, nouvelles séries, épisodes (voir [`docs/sorties.md`](docs/sorties.md)) |
| GET | `/api/v1/catalog/{movie\|tv}/{id}/watch-providers?country=` | « Où regarder » : plateformes par pays (JustWatch, via TMDb) |
| GET | `/api/v1/catalog/genres` | Genres films et séries |
| GET | `/api/v1/catalog/{movie\|tv}/lists/{list}` | « Voir tout » d'une rangée (paginé) |
| GET | `/api/v1/catalog/movie/{id}` | Fiche film |
| GET | `/api/v1/catalog/tv/{id}` | Fiche série |
| GET | `/api/v1/catalog/tv/{id}/season/{n}` | Saison et épisodes |
| GET | `/api/v1/catalog/person/{id}` | Personne et filmographie |
| GET | `/api/v1/catalog/search?query=` | Recherche groupée : films, séries, personnes |
| GET | `/api/v1/catalog/search/{movie\|tv\|person}?query=&page=` | Recherche d'un type (paginée) |

Les images sont chargées directement depuis le CDN de TMDb (`poster_url`, `backdrop_url`…
ou `image_base_url` + taille + `*_path`).

Plus de détails : [`CLAUDE.md`](CLAUDE.md), [`docs/CONTEXT.md`](docs/CONTEXT.md),
[`docs/deploiement.md`](docs/deploiement.md).
