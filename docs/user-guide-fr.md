# Guide utilisateur SecureShare

## Connexion et langue

Ouvrez l'adresse SecureShare de votre organisation et choisissez **Continuer avec Microsoft**. Validez le MFA si demandé. La langue initiale suit le navigateur (français ou anglais). Le sélecteur de langue et le thème du bandeau sont mémorisés sur ce navigateur.

## Envoyer un secret

Choisissez la création d'un lien sécurisé. Ajoutez un texte confidentiel, des fichiers ou les deux. Activez la protection par mot de passe pour les contenus sensibles et utilisez un mot de passe long et unique, éventuellement généré. Choisissez l'expiration et le nombre de récupérations, puis créez le lien. Copiez le lien **complet** avant de quitter la page : le serveur ne peut pas reconstituer sa clé. Communiquez le mot de passe par un autre canal.

Le destinataire ouvre le lien, saisit le mot de passe éventuel et demande l'affichage/téléchargement. Le navigateur déchiffre les données. Enregistrez les fichiers nécessaires avant de fermer ou recharger cette vue. La simple ouverture du lien ne consomme pas une récupération ; son autorisation la réserve. Utilisez des données fictives pour les démonstrations.

## Demander un dépôt client

Créez une demande avec un titre et des instructions non confidentiels, un mot de passe éventuel, une durée et un nombre de dépôts. Deux liens distincts sont proposés :

- **Lien à partager** : à envoyer au client, qui dépose les fichiers chiffrés sans compte.
- **Lien privé de récupération** : à conserver exclusivement pour vous. Il contient votre clé privée et nécessite également votre compte professionnel. Ne l'envoyez jamais au client.

Après le dépôt, utilisez votre lien privé pour récupérer chaque envoi. Si nécessaire, la connexion Microsoft s'ouvre dans un autre onglet afin de ne pas transmettre la clé dans le retour SSO. Revenez ensuite et réessayez. Conservez un export de récupération chiffré avec un mot de passe fort distinct si l'interface le propose. Sans lien privé ni export, la récupération est impossible.

## Historique et suppression

L'accueil présente vos liens avec pagination précédent/suivant. Révoquez un lien actif pour bloquer les nouveaux accès. Les transferts déjà autorisés peuvent terminer pendant leur courte session. Le nettoyage supprime automatiquement les contenus expirés, consommés ou révoqués, normalement sous cinq minutes après la fin des sessions protégées. Ce service ne remplace pas un archivage documentaire permanent.
