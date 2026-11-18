# SecureShare (français)

**Partage temporaire de fichiers et de texte, auto-hébergé et chiffré de bout en bout — une expérience façon WeTransfer pour votre organisation.**
Les employés se connectent avec Microsoft Entra ID ; les destinataires et clients n'ont **aucun compte** à créer.
Tout est chiffré **dans le navigateur** avant de quitter l'appareil : le serveur ne stocke que du chiffré.

[English](README.md)

![Éditeur](docs/screenshots/editor.png) ![Lien prêt](docs/screenshots/result.png)

## Fonctionnalités

**Utilisateurs** : texte, fichiers, dossiers (ZIP automatique), glisser-déposer, progression avec temps restant et **annulation** ; expiration de 5 minutes à **30 jours**, nombre de consultations, **mot de passe** facultatif (intégré au chiffrement) ; **envoi du lien par e-mail depuis l'interface** (5 destinataires, message, modèle FR/EN/ES/SK, copie à soi, rappel automatique après 24 h ; **chaque destinataire reçoit un lien personnel à usage unique** : avec 4 destinataires, les 4 peuvent lire sans pouvoir consommer les ouvertures des autres) ; **liens de dépôt** pour les clients ; QR code, historique des liens actifs, prolongation/révocation, notifications par e-mail ; interface en **français, anglais, espagnol, slovaque**, mode sombre, PWA, responsive ; **complément Outlook** optionnel.

**Administrateurs** : rôle via un groupe Entra, console responsive (vue d'ensemble, utilisateurs avec **blocage/suppression**, liens, audit, paramètres), logo PNG/JPEG/WebP/SVG, limites et quotas, **mode lecture seule**, bouton d'urgence « tout révoquer », **journal d'audit infalsifiable** (chaîne HMAC), alertes, rapport hebdomadaire, sauvegardes SQLite vérifiées (3 conservées), **rotation de la clé `APP_KEY`**.

## Sécurité en bref

AES-256-GCM dans le navigateur, clés par fichier (HKDF), clé dans le *fragment* de l'URL (jamais envoyé au serveur), mot de passe via PBKDF2-SHA256 600 000 itérations, dépôts en RSA-OAEP 3072. CSP stricte, CSRF, limitation de débit, conteneurs en lecture seule sans capacités. Détails : [SECURITY.md](SECURITY.md).
Envoyer un lien par e-mail transmet forcément la clé au système de messagerie : l'interface le signale et recommande un mot de passe transmis par un autre canal.

## Installation

Prérequis : hôte Linux avec Docker Engine et Compose ≥ 2.24.4, OpenSSL, un nom DNS, les ports 80/443 et un tenant Microsoft Entra.

```sh
git clone https://github.com/aurelson101/SecureShare.git /opt/secureshare
cd /opt/secureshare
sudo sh scripts/prepare-runtime.sh          # dossiers, clé applicative, secrets factices
sudoedit .env                               # PUBLIC_URL, ENTRA_*, ADMIN_GROUP_ID, APP_TIMEZONE, MAIL_FROM_NAME…
sudoedit secrets/entra_secret               # la VALEUR du secret client Entra
sudo docker compose build app nginx
sudo docker compose up -d                   # hôte dédié : ajouter -f compose.standalone.yaml
```

1. **Entra** : enregistrez une application web avec l'URI de redirection `https://VOTRE_HOTE/oauth2/callback`, créez un secret, et pour le rôle admin ajoutez la revendication de groupes (`ApplicationGroup`) puis renseignez `ADMIN_GROUP_ID`.
2. **HTTPS** : derrière votre proxy existant (le stack écoute sur `127.0.0.1:8090`) ou en autonome avec Certbot (HTTP-01 ou DNS-01 OVH). Procédure complète : [DEPLOYMENT.md](DEPLOYMENT.md).
3. **E-mail (facultatif)** : application Graph avec certificat et `Mail.Send` limité à une boîte partagée par une portée RBAC Exchange ; voir [docs/identity-and-mail.md](docs/identity-and-mail.md).
4. **Vérifications** : `docker compose ps`, connexion, création d'un lien, ouverture en navigation privée, test d'un dépôt.

Exploitation (sauvegarde, restauration, mises à jour, rotation de clé : `sudo COMPOSE="docker compose" ./scripts/rotate-key.sh`) : [docs/operations.md](docs/operations.md). Complément Outlook : [docs/outlook-addin.md](docs/outlook-addin.md). Guide utilisateur : [docs/user-guide-fr.md](docs/user-guide-fr.md).

## Licence

**[PolyForm Noncommercial 1.0.0](LICENSE)** : usage, étude, modification et partage autorisés pour tout usage **non commercial**. **Tout usage commercial nécessite l'autorisation écrite préalable de l'auteur** ([@aurelson101](https://github.com/aurelson101)). Licence « source disponible », pas une licence open source au sens de l'OSI. Composants tiers : [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
