# Assistants IA (serveur MCP)

Demande du développeur, 15/12/2026, d'après Bingers : un membre branche Vixeo à **son** assistant IA
(Claude, ChatGPT, Gemini, Grok, Le Chat, Perplexity, une appli de code…) et lui demande quoi regarder,
ce qu'il a laissé en plein milieu, ou de marquer un épisode comme vu, directement dans le chat. C'est
l'assistant du membre qui fait le travail (et le paie) : **Vixeo n'appelle aucun modèle d'IA**.

L'adresse à donner à l'assistant : **`https://api.vixeo.app/mcp`**. Toutes les adresses OAuth sont celles du domaine appelé (`OAuthServer::issuer`), **jamais `APP_URL`** (il valait `https://www.vixeo.app` en production le 15/12/2026 : Claude s'inscrivait sur l'appli web et échouait).

## Le protocole

[Model Context Protocol](https://modelcontextprotocol.io), transport « Streamable HTTP » **sans
flux** : chaque requête JSON-RPC (`POST /mcp`) reçoit une seule réponse JSON ; pas de session
(`Mcp-Session-Id`), `GET` et `DELETE /mcp` → 405. Versions comprises : `2025-11-25`, `2025-06-18`,
`2025-03-26`, `2024-11-05` (`App\Services\Assistants\McpServer::VERSIONS`). Méthodes : `initialize`,
`ping`, `tools/list`, `tools/call`, `resources/list` et `prompts/list` (vides) ; une notification
reçoit 202. Écrit à la main, **sans paquet** (Packagist n'est pas joignable depuis le conteneur de
développement ; `laravel/mcp` et Passport auraient demandé une dépendance de plus).

## Connexion de l'assistant (OAuth 2.1)

Ce qu'attend MCP : l'assistant découvre seul où se connecter, s'inscrit, puis envoie le membre se
connecter dans un navigateur. `App\Services\Assistants\OAuthServer`, routes `routes/assistants.php`
(à la racine du domaine de l'API, hors `/api/v1`) :

| Méthode | Adresse | Rôle |
| - | - | - |
| POST | `/mcp` | le serveur MCP ; sans jeton valide : 401 et `WWW-Authenticate: Bearer resource_metadata="…"` |
| GET | `/.well-known/oauth-protected-resource` (et `…/mcp`) | RFC 9728 : la ressource et son serveur d'autorisation |
| GET | `/.well-known/oauth-authorization-server` (et `…/mcp`) | RFC 8414 : les adresses ci-dessous |
| POST | `/oauth/register` | RFC 7591 : l'assistant s'inscrit (client public, sans secret) → `client_id` `vxc_…` |
| GET | `/oauth/authorize` | code + PKCE **S256 obligatoire** ; renvoie le navigateur vers l'appli |
| POST | `/oauth/token` | `authorization_code` (avec `code_verifier`) ou `refresh_token` |
| POST | `/oauth/revoke` | RFC 7009 : le jeton (et sa connexion) ne marche plus |

**Pas de page de connexion dans l'API** (elle ne sert que du JSON) : `/oauth/authorize` vérifie la
demande, la garde 10 minutes en cache et renvoie le navigateur vers **l'appli Flutter**,
`VIXEO_APP_URL/assistants/authorize?request=…`. Le membre, connecté (sinon il se connecte d'abord),
voit le nom de l'assistant et ce qu'il pourra faire, puis **« Autoriser »** ou **« Refuser »** ;
l'appli appelle l'API (comme la connexion d'une TV, `docs/connexion-tv.md`) :

| Méthode | Route (`/api/v1`, connecté) | Rôle |
| - | - | - |
| POST | `/assistants/authorizations/lookup` `{request}` | nom de l'assistant (`client_name`) et domaine de retour (`redirect_host`) |
| POST | `/assistants/authorizations/approve` `{request}` | `redirect_url` : l'adresse de retour de l'assistant avec `code`, `state`, `iss` |
| POST | `/assistants/authorizations/deny` `{request}` | `redirect_url` avec `error=access_denied` |
| GET | `/me/assistants` | les assistants connectés (`id`, `name`, `connected_at`, `last_used_at`) |
| DELETE | `/me/assistants/{id}` | déconnecter un assistant : ses jetons ne marchent plus |

Une demande expirée ou déjà traitée : 410 « Cette demande a expiré. Recommencez depuis votre
assistant. ». L'appli envoie ensuite le navigateur vers `redirect_url`.

- **Adresses de retour** acceptées à l'inscription : `https`, `http` vers `localhost` / `127.0.0.1`
  (assistant sur l'ordinateur), ou le schéma d'une appli (`cursor://…`) ; jamais `javascript:`,
  `data:`, `file:`… Une adresse de retour inconnue ou un client inconnu : erreur JSON, aucune
  redirection.
- **Jetons** (`assistant_connections`) : accès `vxa_…` (1 jour), rafraîchissement `vxr_…`
  (180 jours, **changé à chaque usage** : l'ancien ne marche plus). **Seuls leurs SHA-256 sont
  gardés.** Ce ne sont **pas** des jetons Sanctum : ils n'ouvrent que `/mcp`, jamais le reste de
  l'API, et n'apparaissent pas dans « Appareils connectés ».
- Code d'autorisation : 5 minutes, une seule fois, lié au client, à l'adresse de retour et au défi
  PKCE.
- Supprimer le compte supprime ses connexions (clé étrangère).
- Limites : `assistants-oauth` (30 par minute et par adresse IP) et `mcp` (120 appels par minute et
  par jeton).

## Les outils

`App\Services\Assistants\AssistantTools` : noms et paramètres **en anglais** (`movie`, `tv`, demande
du développeur), textes de TMDb en français. Les titres sont désignés par leur `type` (`movie` ou
`tv`) et leur identifiant TMDb (`id`). Notes des membres **sur 5** (comme les applis).

| Outil | Ce qu'il fait |
| - | - |
| `search_titles` | chercher un film ou une série par son titre (identifiants TMDb) |
| `get_title` | fiche d'un titre (résumé, genres, note IMDb sinon TMDb, durée ou saisons, prochain épisode) et son état pour le membre : « À voir », vu, J'aime, sa note |
| `get_season` | épisodes d'une saison, chacun vu ou non |
| `get_watch_providers` | « Où regarder » (JustWatch) dans un pays (`FR` par défaut) |
| `get_my_library` | « À voir » (`watchlist`), vus (`watched`), J'aime (`liked`) ou « Continuer à regarder », 50 par page |
| `get_shows_in_progress` | séries commencées et pas finies : épisode suivant, épisodes restants |
| `get_my_ratings` | notes et commentaires du membre |
| `get_recommendations` | titres pas encore vus, d'après les J'aime, les notes de 4/5 et plus et les derniers vus (recommandations TMDb croisées) ; `with_username` : pour regarder **à deux** (goûts des deux, rien de déjà vu par l'un ou l'autre) ; sans historique : les tendances de la semaine |
| `get_member` | profil d'un autre membre **comme l'appli le montre** : compte public, ou privé à ses abonnés acceptés ; jamais un compte bloqué ou suspendu ; commentaires avec spoilers masqués |
| `mark_watched` | marquer vu (ou non vu, `watched: false`) un film, une série entière, une saison (ses épisodes déjà diffusés) ou un épisode ; `include_previous` : l'épisode et tous ceux d'avant |
| `set_watchlist` | ajouter à « À voir » ou en retirer |
| `set_liked` | J'aime ❤ ou plus |

Toute écriture passe par `ProfileSync` (comme depuis les applis : instantané d'affichage, fil
d'actualité, visionnages). Une erreur de l'assistant (argument faux, titre inconnu, compte privé)
lui est dite (`isError: true`, en anglais, pour qu'il se corrige) ; une panne de TMDb aussi.

## Dans l'appli

« Paramètres » → « Assistants IA » : la liste des assistants, une page par assistant avec la marche
à suivre et l'adresse à copier, des exemples de questions, et les assistants connectés (à
déconnecter). Voir `vixeo_frontend/CLAUDE.md`.

Tests : `tests/Feature/Api/V1/AssistantsTest.php`.

## Essayer

```bash
npx @modelcontextprotocol/inspector   # « Streamable HTTP », adresse http://localhost:8000/mcp
```

L'inspecteur fait tout le parcours OAuth ; l'appli doit tourner sur `VIXEO_APP_URL` pour autoriser.
