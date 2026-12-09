# [DigiBoard] [23.3.2] - Accueil et listing simplifié des risques bien plus rapides en multi-société

Description : sur une instance multi-société, le listing simplifié des risques et les statistiques Digirisk de l'accueil s'ouvrent en quelques dixièmes de seconde au lieu d'une dizaine de secondes, et la description des risques s'affiche avec ses vrais retours à la ligne.

**Cette version demande Saturne 23.13.0 ou supérieur.**

## Améliorations & corrections

### Rapidité en multi-société

* Le listing simplifié des risques et les statistiques Digirisk de l'accueil lisent la liste des entités sans charger toute la configuration de chacune : sur une instance d'environ 120 entités, la page passe d'une dizaine de secondes à quelques dixièmes.
* Les statistiques Digirisk de l'accueil chargent une seule fois les groupements et unités de travail accessibles, au lieu de les recharger pour chaque site.

### Listing simplifié des risques

* La description du risque et le commentaire de l'évaluation affichent leurs retours à la ligne, au lieu de « \n » au milieu du texte ; l'infobulle du commentaire garde aussi ses retours à la ligne.

### Affichage et installation

* Après une mise à jour de DigiBoard ou de Saturne, le navigateur charge tout de suite les nouveaux styles et scripts, sans Ctrl+F5 ; l'accueil ne charge plus deux fois la feuille de style de Saturne.
* Si Saturne est introuvable, DigiBoard l'indique par un message clair au lieu d'une page d'erreur.
* Les classes de Digirisk utilisées par l'accueil sont trouvées aussi quand les modules sont installés dans un autre dossier que `custom/`.

## Testez les nouveautés maintenant

**Allez tester le tableau de bord DigiBoard sur la démo : [https://demodoli.digirisk.com/](https://demodoli.digirisk.com/)**

## Comparaison des versions [23.3.1](https://github.com/Evarisk/digiboard/compare/23.3.1...23.3.2) et 23.3.2

* [#153] [Risk] fix: entités lues sans charger les constantes de chacune, listing simplifié et statistiques Digirisk [`efa829bb`](https://github.com/Evarisk/digiboard/commit/efa829bb)
* [#150] [Risk] fix: sauts de ligne de la description et du commentaire du listing simplifié affichés en « \n » [`75b36165`](https://github.com/Evarisk/digiboard/commit/75b36165)
* [#147] [CI] fix: DigiriskElement is outside the PHPStan scan, like the other Digirisk classes [`ab6295d7`](https://github.com/Evarisk/digiboard/commit/ab6295d7)
* [#147] [Dashboard] fix: load the reachable GP/UT once for all the sites of the Digirisk stats [`8a695f5b`](https://github.com/Evarisk/digiboard/commit/8a695f5b)
* [#145] [Assets] fix: drop the second saturne.min.css of the index, saturne_header() already loads it [`0dbdd64a`](https://github.com/Evarisk/digiboard/commit/0dbdd64a)
* [#145] [Assets] fix: version the assets printed by hand through saturne_asset_full_url [`a96da160`](https://github.com/Evarisk/digiboard/commit/a96da160)
* [#143] [Saturne] fix: message explicite quand l'amorçage ne trouve pas Saturne [`93341f4b`](https://github.com/Evarisk/digiboard/commit/93341f4b)
* [#141] [CI] chore: baseline PHPStan, appels sur Accident désormais analysés [`9706ecba`](https://github.com/Evarisk/digiboard/commit/9706ecba)
* [#141] [Dashboard] fix: inclure les classes de Digirisk par dol_include_once [`742fd93e`](https://github.com/Evarisk/digiboard/commit/742fd93e)
