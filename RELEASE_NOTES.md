# [DigiBoard] [23.4.1] - Listing simplifié et statistiques alignés sur les établissements de chaque utilisateur

Description : sur une instance multi-société, le listing simplifié des risques et les statistiques Digirisk de l'accueil suivent la même règle que la bibliothèque de risques partagée : chaque utilisateur y retrouve les établissements dont il lit les risques.

**Cette version demande Saturne 23.17.0 ou supérieur.**

## Améliorations & corrections

### Listing simplifié des risques

* La liste, les compteurs, le filtre par établissement et les exports CSV et Excel portent sur les établissements où l'utilisateur a un accès et le droit de lecture des risques de Digirisk.
* L'entrée de menu du listing s'affiche pour les utilisateurs qui ont ce droit, comme celle de la bibliothèque de risques.

### Statistiques Digirisk de l'accueil

* Le tableau par site suit la même règle, et l'établissement courant y figure toujours.

### Droits à vérifier en multi-société

* Un utilisateur qui suit plusieurs établissements a besoin, dans chacun, d'un accès Multi-société et du droit de lecture des risques de Digirisk. Ces droits se règlent dans l'onglet Permissions de sa fiche ou de son groupe.
* Les super-administrateurs gardent la vue de tous les établissements. Rien ne change sur une instance sans Multi-société, sauf que le listing demande aussi le droit de lecture des risques.

## Testez les nouveautés maintenant

**Allez tester le listing simplifié des risques sur la démo : [https://demodoli.digirisk.com/](https://demodoli.digirisk.com/)**

## Comparaison des versions [23.4.0](https://github.com/Evarisk/digiboard/compare/23.4.0...23.4.1) et 23.4.1

* [#173] [Risk] fix: listing simplifié et statistiques sur les établissements de l'utilisateur [`f424148e`](https://github.com/Evarisk/digiboard/commit/f424148e)
* [#171] [CI] add: contrôle du jeton CSRF dans l'intégration continue [`41350d9b`](https://github.com/Evarisk/digiboard/commit/41350d9b)
