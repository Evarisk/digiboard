# [DigiBoard] [23.4.0] - Bibliothèque de risques partagée entre les entités

Description : les risques communs à plusieurs entités se gèrent une seule fois, dans une **bibliothèque partagée**. Un modèle de risque s'applique en quelques clics aux groupements et unités de travail (GP/UT) de toutes les entités, avec son plan d'action, et sa modification est reportée partout. Les GP/UT types (bureaux, atelier, entrepôt…) se gèrent de la même façon, avec les risques qu'ils portent.

**Cette version demande Saturne 23.14.0 ou supérieur.**

## 🎬 La nouveauté en vidéo

<a href="https://youtu.be/AKO-KfN9x2g"><img src="https://raw.githubusercontent.com/nicolas-eoxia/digiboard/refs/heads/assets/release-23.4.0/video_poster_23.4.0.jpeg" alt="Les risques communs, gérés une seule fois, en vidéo (46 s)"></a>

*Cliquez sur l'image pour voir la vidéo sur YouTube (46 s).*

## Nouvelles fonctionnalités et innovations

### Bibliothèque de risques partagée

* **Des modèles de risques** : chaque modèle porte une catégorie de danger, une description, une cotation et un plan d'action. La liste se filtre par établissement, catégorie, niveau et application.
* **Une application à toutes les entités** : sur la fiche du modèle, cochez les GP/UT concernés. Chacun reçoit un vrai risque Digirisk de son entité, avec une tâche par action : il apparaît dans la liste des risques et dans le document unique, sans partage Multi-société.
* **Un retrait sans perte** : un GP/UT décoché voit son risque archivé ; recoché, il le retrouve.

<img src="https://raw.githubusercontent.com/nicolas-eoxia/digiboard/refs/heads/assets/release-23.4.0/bibliotheque.png" alt="Bibliothèque de risques partagée : modèles avec leur catégorie, leur cotation et leur plan d'action">

### Modifications reportées partout

* **Un changement, tous les risques à jour** : la catégorie, la description et le plan d'action du modèle sont reportés sur tous ses risques. Une nouvelle cotation leur donne une nouvelle évaluation ; l'ancienne reste dans l'historique.
* **Les évaluations du terrain sont gardées** : un risque réévalué dans son GP/UT garde sa cotation. La fiche du modèle les compte, et le bouton « Remettre au niveau du modèle » les réaligne si vous le demandez.
* **Même sur des centaines de GP/UT** : une barre montre l'avancement. Si la connexion coupe ou si l'onglet est fermé, le report reprend là où il s'était arrêté.

<img src="https://raw.githubusercontent.com/nicolas-eoxia/digiboard/refs/heads/assets/release-23.4.0/modele.png" alt="Fiche d'un modèle : plan d'action, GP/UT cochés par entité, risques réévalués ou modifiés sur place signalés">

### Bibliothèque de GP/UT partagée

* **Des GP/UT types** : un modèle porte un libellé, une description et la liste de ses risques. Appliqué à une entité, il y crée un GP/UT avec tous ces risques.
* **Vos GP/UT existants rattachés** : DigiBoard propose, entité par entité, celui qui correspond au modèle. Un bouton prend toutes les propositions d'un coup.
* **Rien d'appliqué sans votre accord** : avant d'enregistrer, un récapitulatif compte les GP/UT créés, rattachés, retirés ou renommés.
* **Un rattachement réversible** : retirer le modèle rend au GP/UT son libellé, sa description et ses imports de risques partagés.
* **Un import depuis un groupement** : ses GP/UT deviennent des modèles, avec leurs risques, leur cotation et leurs tâches comme plan d'action.
* **Une modification reportée partout** : libellé, description et risques du modèle s'appliquent à tous les GP/UT qui lui sont liés.

<img src="https://raw.githubusercontent.com/nicolas-eoxia/digiboard/refs/heads/assets/release-23.4.0/gput.png" alt="Bibliothèque de GP/UT partagée : modèles Atelier, Bureaux et Entrepôt, avec leurs risques">

### Bibliothèque Evarisk, import et export

* **17 risques prêts à l'emploi** : le bouton « Bibliothèque Evarisk » importe des modèles rédigés par Evarisk, avec leur plan d'action. L'adresse lue se change dans la configuration du module.
* **Import et export CSV** : un fichier d'une ligne par modèle. Un code déjà connu met son modèle à jour.

### Droits par entité

* La bibliothèque n'affiche et ne modifie que les entités où l'utilisateur a le droit de modifier les risques. Un modèle de risque ou de GP/UT appliqué aussi ailleurs peut être appliqué, mais pas modifié ni supprimé : un cadenas l'indique.

## Améliorations & corrections

### Listing simplifié des risques

* La pagination fonctionne : les flèches apparaissent dès la première page, et le nombre de lignes comme la page saisie sont pris en compte.
* Une page au-delà de la fin de la liste ramène à la première, au lieu d'une liste vide.

## Testez les nouveautés maintenant

**Allez tester la bibliothèque de risques partagée sur la démo : [https://demodoli.digirisk.com/](https://demodoli.digirisk.com/)**

## Comparaison des versions [23.3.2](https://github.com/Evarisk/digiboard/compare/23.3.2...23.4.0) et 23.4.0

* [#164] [RiskLibrary] fix: menu « Bibliothèque de GP/UT » coupé à « Bibliothèque de GP » [`9ee41b0b`](https://github.com/Evarisk/digiboard/commit/9ee41b0b)
* [#166] [RiskLibrary] fix: retirer un modèle d'un GP/UT rattaché lui rend ce que le rattachement lui avait pris [`62b13e49`](https://github.com/Evarisk/digiboard/commit/62b13e49)
* [#155] [RiskLibrary] feat: cotation exacte à l'import, et modèles importés laissés tels quels au réimport [`256dc541`](https://github.com/Evarisk/digiboard/commit/256dc541)
* [#155] [RiskLibrary] fix: droits vérifiés dans chaque entité pour les modèles de GP/UT [`88f6bc61`](https://github.com/Evarisk/digiboard/commit/88f6bc61)
* [#155] [RiskLibrary] feat: application et mise à jour d'un modèle de GP/UT par lots, avec progression et reprise [`e3d6dd8d`](https://github.com/Evarisk/digiboard/commit/e3d6dd8d)
* [#155] [RiskLibrary] fix: un GP/UT de site n'est proposé qu'au modèle qui lui correspond le mieux [`34a7a02c`](https://github.com/Evarisk/digiboard/commit/34a7a02c)
* [#155] [RiskLibrary] feat: bouton « Bibliothèque de GP/UT » en tête du titre de la bibliothèque de risques [`c4012de5`](https://github.com/Evarisk/digiboard/commit/c4012de5)
* [#155] [RiskLibrary] fix: page des modèles de GP/UT alignée sur la bibliothèque de risques [`a974137a`](https://github.com/Evarisk/digiboard/commit/a974137a)
* [#155] [RiskLibrary] feat: modèles de GP/UT de la bibliothèque partagée, créés ou rattachés dans chaque entité [`bbb19227`](https://github.com/Evarisk/digiboard/commit/bbb19227)
* [#149] [RiskLibrary] feat: application et report par lots, avec progression et reprise [`90a5c1fa`](https://github.com/Evarisk/digiboard/commit/90a5c1fa)
* [#149] [RiskLibrary] feat: droits vérifiés dans chaque entité, modèle verrouillé hors de ses droits [`88cc5258`](https://github.com/Evarisk/digiboard/commit/88cc5258)
* [#149] [RiskLibrary] feat: cotation réévaluée sur place gardée, remise au niveau du modèle, modifications locales signalées [`abe7bac1`](https://github.com/Evarisk/digiboard/commit/abe7bac1)
* [#149] [RiskLibrary] fix: la page tapée dans la navigation de la liste est lue (pageplusone) [`eb6a58a7`](https://github.com/Evarisk/digiboard/commit/eb6a58a7)
* [#156] [Risk] fix: retour en page 1 quand la page demandée dépasse la fin de la liste [`f19e9dba`](https://github.com/Evarisk/digiboard/commit/f19e9dba)
* [#156] [Risk] fix: pagination du listing simplifié : flèches dès la page 1, choix de la limite, page tapée [`61be1db5`](https://github.com/Evarisk/digiboard/commit/61be1db5)
* [#149] [RiskLibrary] feat: filtres sur une ligne, import d'un CSV par un bouton du titre [`826ab538`](https://github.com/Evarisk/digiboard/commit/826ab538)
* [#149] [RiskLibrary] feat: filtres, tri et pagination de la liste des modèles [`964d5934`](https://github.com/Evarisk/digiboard/commit/964d5934)
* [#149] [RiskLibrary] feat: fiche par modèle, pictos de catégorie, liste d'actions collée, bibliothèque Evarisk depuis GitHub [`87300984`](https://github.com/Evarisk/digiboard/commit/87300984)
* [#149] [RiskLibrary] feat: plan d'action des modèles, page au design moderne de DigiBoard [`3f31ea7c`](https://github.com/Evarisk/digiboard/commit/3f31ea7c)
* [#149] [CI] chore: classes Risk et RiskAssessment de Digirisk ignorées par PHPStan dans la bibliothèque partagée [`b671546f`](https://github.com/Evarisk/digiboard/commit/b671546f)
* [#149] [RiskLibrary] feat: POC de bibliothèque de risques partagée entre les entités [`8bd821ba`](https://github.com/Evarisk/digiboard/commit/8bd821ba)
