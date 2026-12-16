# Compte : connexion par e-mail, appareils, suppression et export

Vixeo n'utilise pas de mot de passe. La connexion par e-mail repose sur un **lien de connexion**
envoyé à l'adresse (demande du développeur, 16/12/2026 : « uniquement avec une URL ») ; l'appli
Android TV, où l'on ne peut pas ouvrir un lien, garde le **code à six chiffres**.

## Connexion par lien

Le lien ne sert **que sur l'appareil qui l'a demandé** (PKCE, RFC 7636) : sans cela, quelqu'un qui
demanderait un lien pour l'adresse d'un autre serait connecté dès que cet autre l'ouvrirait.

1. `POST /api/v1/auth/email/link` avec `{email, code_challenge, redirect_uri?}` : l'appli garde un
   secret (`code_verifier`) et envoie son empreinte S256. L'e-mail (`EmailLoginLink`) contient un
   lien valable 15 minutes (`EmailLogins::LINK_TTL`), à usage unique, gardé haché dans le cache. La
   réponse est la même que l'adresse ait un compte ou non ; codes et liens partagent la limite :
   3 par adresse et 10 par adresse IP toutes les 10 minutes.
   - Android et le web : le lien est `VIXEO_APP_URL/auth/email?token=…`, une page de l'appli
     (Android App Link : le lien ouvre l'appli directement ; le web : la même page).
   - Windows : `redirect_uri` = `http://127.0.0.1:{port}/auth` (le petit serveur de l'appli sur
     l'appareil, rien d'autre n'est accepté) ; le lien passe par `GET /api/v1/auth/email/open?token=`,
     qui renvoie le navigateur (303) vers ce serveur avec le jeton. Il ne consomme pas le lien.
2. `POST /api/v1/auth/email/link/verify` avec `{token, code_verifier, device_name}` : même réponse
   que `auth/email/verify` (compte : `{token, user, created: false, needs_profile_setup}` ; adresse
   inconnue : `registration_ticket`, aucun compte créé). Un `code_verifier` qui ne correspond pas
   (lien ouvert sur un autre appareil) répond 422 « Ouvrez ce lien sur l’appareil où vous avez
   demandé la connexion. » **sans consommer le lien** ; 20 échecs au plus par adresse IP en
   15 minutes.

Le jeton est dans l'adresse du lien (c'est le principe d'un lien de connexion), mais il ne sert à
rien sans le secret de l'appareil.

## Connexion et inscription par code (Android TV)

1. `POST /api/v1/auth/email/code` avec `{email}` : envoie un code valable 10 minutes
   (`EmailLogins::OTP_TTL`), haché dans le cache, remplacé par une nouvelle demande. La réponse est la
   même que l'adresse ait un compte ou non. Au plus 3 codes par adresse et 10 par adresse IP toutes
   les 10 minutes.
2. `POST /api/v1/auth/email/verify` avec `{email, code, device_name}` : 5 essais faux au plus par
   adresse (20 par adresse IP) en 10 minutes ; un code juste ne sert qu'une fois.
   - Adresse d'un compte : `{token, user, created: false, needs_profile_setup}`. L'adresse devient
     vérifiée.
   - Adresse inconnue : **aucun compte n'est créé** ; `{registration_required: true,
     registration_ticket, created: true}`. Le ticket (64 caractères, 10 minutes, une fois) prouve
     l'adresse.
3. `POST /api/v1/auth/register/profile` avec `{registration_ticket, device_name, name, username, bio?,
   avatar, cover, social_links?}` : crée le compte et son profil (une seule ligne de `users`), avec
   l'adresse vérifiée, et répond `201 {token, user, created: true, needs_profile_setup: false}`. Un
   pseudo pris ou réservé (`Usernames::RESERVED`) répond 422 sans consommer le ticket. Le premier
   lancement de l'appli (`onboarded` faux) reste à faire.

« Continuer avec Google / Apple » suit le même chemin pour une identité nouvelle : un
`registration_ticket`, puis `auth/register/profile` (`docs/connexion-sociale.md`).

## Changer d'adresse e-mail

`POST /api/v1/me/email` avec `{email, redirect_uri, code_challenge}` envoie un lien de confirmation
à la nouvelle adresse. L'adresse actuelle reste active tant que le lien n'a pas été ouvert ; sa
consommation (`GET /api/v1/auth/email/consume?token=`, ouvert par le navigateur) valide la nouvelle
adresse et revient vers l'application avec un code temporaire lié au challenge PKCE, qu'elle échange
sur `POST /api/v1/auth/email/token` avec `{code, code_verifier, device_name}`. Le lien et le code ne
servent qu'une fois.

## Appareils connectés

- Chaque connexion crée un jeton Sanctum portant le nom de l'appareil (`device_name`).
- Un jeton expire après 180 jours (`SANCTUM_EXPIRATION`, en minutes ; 0 = jamais).
- `GET /api/v1/me/devices` : liste les appareils connectés.
- `DELETE /api/v1/me/devices/{id}` : déconnecte un appareil.
- `POST /api/v1/auth/logout` : déconnecte l'appareil courant.

## Supprimer le compte

`POST /api/v1/me/delete` sans champ secret supprime le compte, son profil, ses données et tous ses jetons.
La session authentifiée confirme l'action. C'est définitif.

## Exporter ses données

`POST /api/v1/me/export` envoie un fichier JSON à l'adresse du compte : profil, bibliothèque, progression,
appareils et données sociales. Aucun secret d'authentification n'est exporté.

## E-mails

Les codes de connexion, les liens de changement d'adresse et les exports partent avec le mailer configuré (`MAIL_*`). En local,
`MAIL_MAILER=log` les écrit dans `storage/logs/laravel.log`. En production, configurez un service d'envoi
fiable dans Forge.
