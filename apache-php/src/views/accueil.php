<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Procédure de Naturalisation — Escape Game</title>
  <link rel="icon" href="/assets/icons/document.png" />
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
  <link rel="stylesheet" href="/assets/css/style.css" />
</head>
<body>
  <div id="app">
    <div id="map"></div>

    <aside>
      <div class="brand">
        <div class="tricolor"></div>
        <div>
          <h1>Naturalisation</h1>
          <small>Escape game géographique à Paris</small>
        </div>
      </div>

      <div v-if="pseudoJoueur" class="player-pill">
        Candidat : {{ pseudoJoueur }}
      </div>

      <div class="hud">
        <div class="stat">
          <span>Temps écoulé</span>
          <strong>{{ tempsFormate }}</strong>
        </div>
        <div class="stat">
          <span>Score estimé</span>
          <strong>{{ scoreCourant }} pts</strong>
        </div>
      </div>

      <div class="hint-banner" v-if="directionCourante">
        <strong>Prochaine destination</strong>
        {{ directionCourante }}
      </div>

      <label class="toggle-wms">
        <span>
          <input type="checkbox" v-model="tricheActive" @change="toggleHeatmap" />
          Carte de chaleur (WMS)
        </span>
        <small>-100 pts</small>
      </label>

      <h3>Inventaire ({{ inventaire.length }})</h3>
      <div v-if="inventaire.length === 0" class="empty">Aucun justificatif récupéré.</div>
      <div
        v-for="obj in inventaire"
        :key="obj.id"
        class="item"
        :class="{ selected: objetSelectionneId === obj.id }"
        @click="objetSelectionneId = obj.id"
      >
        <img v-if="obj.icone && obj.icone.url" :src="urlIcone(obj.icone.url)" :alt="obj.nom" />
        <span>{{ obj.nom }}</span>
      </div>

      <h3>Hall of Fame (Top 10)</h3>
      <ul class="leaderboard">
        <li v-for="(s, idx) in topScores" :key="s.id">
          <span>{{ idx + 1 }}. {{ s.pseudo }}</span>
          <span>{{ s.score }} pts · {{ s.duree_secondes }}s</span>
        </li>
      </ul>
    </aside>

    <!-- Écran d'accueil : pseudo obligatoire avant de démarrer le chrono -->
    <div v-if="!partieLancee" class="overlay">
      <div class="modal-box">
        <h2>Bienvenue dans la procédure</h2>
        <p class="subtitle">Objectif : décrocher votre décret de naturalisation le plus vite possible.</p>
        <p>Entrez votre pseudo pour lancer le chronomètre et commencer à Paris.</p>
        <input
          v-model="pseudoSaisi"
          maxlength="60"
          placeholder="Votre pseudo (ex. Koffi_18M)"
          @keyup.enter="demarrerPartie"
          autofocus
        />
        <p v-if="erreurPseudo" class="error-msg">{{ erreurPseudo }}</p>
        <div class="modal-actions">
          <button class="primary" @click="demarrerPartie">Commencer la partie</button>
        </div>
      </div>
    </div>

    <!-- Modale d'interaction / énigme / fin de partie -->
    <div v-if="partieLancee && modale.ouverte" class="overlay" @click.self="fermerModale">
      <div class="modal-box">
        <h3>{{ modale.titre }}</h3>
        <p v-if="modale.sousNom" class="subtitle">{{ modale.sousNom }}</p>
        <p v-if="modale.message">{{ modale.message }}</p>

        <div v-if="modale.indice" class="indice-box">
          <strong>Indice :</strong> {{ modale.indice }}
        </div>
        <div v-if="modale.direction" class="direction-box">
          <strong>Où aller :</strong> {{ modale.direction }}
        </div>

        <div v-if="modale.type === 'code_input'">
          <input
            v-model="codeSaisi"
            maxlength="4"
            placeholder="Code à 4 chiffres"
            @keyup.enter="validerCode"
          />
          <p v-if="modale.erreur" class="error-msg">{{ modale.erreur }}</p>
          <div class="modal-actions">
            <button @click="fermerModale">Annuler</button>
            <button class="primary" :disabled="validationEnCours" @click="validerCode">
              {{ validationEnCours ? 'Vérification...' : 'Valider' }}
            </button>
          </div>
        </div>

        <div v-else-if="modale.type === 'fin'">
          <p v-if="scoreSauvegarde" class="success-text">
            Score enregistré pour {{ pseudoJoueur }} !
          </p>
          <div class="modal-actions">
            <button class="primary" @click="fermerModale">Voir le classement</button>
          </div>
        </div>

        <div v-else class="modal-actions">
          <button class="primary" @click="fermerModale">Compris</button>
        </div>
      </div>
    </div>
  </div>

  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="https://unpkg.com/vue@3/dist/vue.global.prod.js"></script>
  <script>
    const { createApp } = Vue;

    // Destinations affichées après chaque étape (séparées des indices SQL pour éviter les répétitions)
    const DESTINATIONS = {
      1: 'Mairie du 4e arrondissement.',
      2: 'Archives de Paris (19e), avec cette attestation sélectionnée.',
      3: 'Panthéon (5e) — zoomez si le marqueur n’apparaît pas.',
      4: 'Ministère de l’Intérieur (Place Beauvau, 8e) — zoomez si besoin.',
      5: 'Quai d’Orsay (7e) — zoomez si le marqueur n’apparaît pas.',
      7: 'Palais de l’Élysée (8e) pour récupérer le décret final.'
    };

    createApp({
      data() {
        return {
          map: null,
          markersLayer: null,
          heatmapLayer: null,
          tricheActive: false,
          nbActivationsHeatmap: 0,
          iconCacheBust: Date.now(),
          objetsActifs: [],
          recuperesIds: [],
          debloquesIds: [],
          objetSelectionneId: null,
          topScores: [],
          pseudoSaisi: '',
          pseudoJoueur: '',
          erreurPseudo: '',
          partieLancee: false,
          partieTerminee: false,
          scoreSauvegarde: false,
          dureeSecondes: 0,
          timerId: null,
          directionCourante: 'Préfecture de Paris (Île de la Cité).',
          codeSaisi: '',
          validationEnCours: false,
          modale: {
            ouverte: false,
            type: 'info',
            titre: '',
            sousNom: '',
            message: '',
            indice: '',
            direction: '',
            erreur: '',
            objet: null
          }
        };
      },
      computed: {
        inventaire() {
          return this.objetsActifs.filter(o => this.recuperesIds.includes(o.id));
        },
        scoreCourant() {
          const base = this.recuperesIds.length * 200;
          const penaliteTemps = Math.floor(this.dureeSecondes / 10) * 5;
          const penaliteTriche = this.nbActivationsHeatmap * 100;
          return Math.max(0, base - penaliteTemps - penaliteTriche);
        },
        tempsFormate() {
          const m = Math.floor(this.dureeSecondes / 60);
          const s = this.dureeSecondes % 60;
          return m > 0 ? `${m}m ${String(s).padStart(2, '0')}s` : `${s}s`;
        }
      },
      async mounted() {
        this.map = L.map('map').setView([48.8566, 2.3522], 13);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
          attribution: '&copy; OpenStreetMap'
        }).addTo(this.map);

        this.heatmapLayer = L.tileLayer.wms('http://localhost:8080/geoserver/naturalisation/wms', {
          layers: 'naturalisation:objet',
          format: 'image/png',
          transparent: true
        });

        this.markersLayer = L.layerGroup().addTo(this.map);
        this.map.on('zoomend', () => this.rendreMarqueurs());

        await this.chargerScores();
        await this.chargerObjetsDepart();
      },
      beforeUnmount() {
        clearInterval(this.timerId);
      },
      methods: {
        urlIcone(url) {
          if (!url) return '';
          const sep = url.includes('?') ? '&' : '?';
          return `${url}${sep}v=${this.iconCacheBust}`;
        },
        demarrerPartie() {
          const p = this.pseudoSaisi.trim();
          if (p.length < 2) {
            this.erreurPseudo = 'Saisissez un pseudo d’au moins 2 caractères.';
            return;
          }
          this.pseudoJoueur = p;
          this.erreurPseudo = '';
          this.partieLancee = true;
          this.timerId = setInterval(() => {
            if (!this.partieTerminee) this.dureeSecondes += 1;
          }, 1000);
        },
        toggleHeatmap() {
          if (this.tricheActive) {
            this.heatmapLayer.addTo(this.map);
            this.nbActivationsHeatmap += 1;
          } else {
            this.map.removeLayer(this.heatmapLayer);
          }
        },
        async chargerScores() {
          const res = await fetch('/api/scores');
          if (res.ok) this.topScores = await res.json();
        },
        async chargerObjetsDepart() {
          const res = await fetch('/api/objets');
          if (!res.ok) return;
          this.objetsActifs = await res.json();
          this.rendreMarqueurs();
        },
        rendreMarqueurs() {
          this.markersLayer.clearLayers();
          const zoom = this.map.getZoom();

          for (const obj of this.objetsActifs) {
            if (this.recuperesIds.includes(obj.id)) continue;
            if (zoom < obj.min_zoom_visible) continue;

            const icon = L.icon({
              iconUrl: this.urlIcone(obj.icone.url),
              iconSize: obj.icone.taille,
              iconAnchor: obj.icone.position
            });

            const marker = L.marker([obj.latitude, obj.longitude], { icon });
            marker.on('click', () => this.gererClicObjet(obj));
            marker.addTo(this.markersLayer);
          }
        },
        async gererClicObjet(obj) {
          if (obj.type_objet === 'recuperable' || obj.type_objet === 'final') {
            if (!this.recuperesIds.includes(obj.id)) {
              this.recuperesIds.push(obj.id);
            }
            this.objetSelectionneId = obj.id;
            this.rendreMarqueurs();

            if (obj.est_final || obj.type_objet === 'final') {
              this.partieTerminee = true;
              clearInterval(this.timerId);
              this.directionCourante = 'Procédure terminée !';
              await this.enregistrerScore();
              this.modale = {
                ouverte: true,
                type: 'fin',
                titre: 'Félicitations !',
                sousNom: obj.nom,
                message: `Score final : ${this.scoreCourant} pts en ${this.tempsFormate}.`,
                indice: '',
                direction: '',
                erreur: '',
                objet: obj
              };
            } else {
              const dir = DESTINATIONS[obj.id] || '';
              if (dir) this.directionCourante = dir;
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: obj.nom,
                sousNom: 'Ajouté à l’inventaire',
                message: obj.description || '',
                indice: '',
                direction: dir,
                erreur: '',
                objet: obj
              };
            }
            return;
          }

          if (obj.type_objet === 'code') {
            const dir = DESTINATIONS[obj.id] || '';
            if (dir) this.directionCourante = dir;
            this.modale = {
              ouverte: true,
              type: 'info',
              titre: obj.nom,
              sousNom: obj.description || '',
              message: 'Trouvez le code à 4 chiffres pour déposer votre dossier.',
              indice: obj.indice || '',
              direction: dir,
              erreur: '',
              objet: obj
            };
            return;
          }

          // Évite de redemander un code ou objet déjà validé
          if (this.debloquesIds.includes(obj.id)) {
            const dir = DESTINATIONS[obj.id] || '';
            this.modale = {
              ouverte: true,
              type: 'info',
              titre: obj.nom,
              sousNom: 'Étape déjà validée',
              message: '',
              indice: '',
              direction: dir,
              erreur: '',
              objet: obj
            };
            return;
          }

          if (obj.type_objet === 'bloque_objet') {
            const res = await fetch(`/api/objets/${obj.id}/debloquer-objet`, {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ objet_id: this.objetSelectionneId })
            });
            const data = res.ok ? await res.json() : { debloque: false };

            if (data.debloque && data.objet_libere) {
              this.debloquesIds.push(obj.id);
              this.ajouterObjetSiAbsent(data.objet_libere);
              const dir = DESTINATIONS[obj.id] || `Récupérez « ${data.objet_libere.nom} ».`;
              this.directionCourante = dir;
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: 'Étape débloquée',
                sousNom: obj.nom,
                message: `Nouvel objet disponible : ${data.objet_libere.nom}.`,
                indice: '',
                direction: dir,
                erreur: '',
                objet: obj
              };
            } else {
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: obj.nom,
                sousNom: obj.description || 'Accès bloqué',
                message: '',
                indice: data.indice || obj.indice || '',
                direction: 'Passez par le Panthéon (5e) si vous ne l’avez pas encore.',
                erreur: '',
                objet: obj
              };
            }
            return;
          }

          if (obj.type_objet === 'bloque_code') {
            this.codeSaisi = '';
            this.modale = {
              ouverte: true,
              type: 'code_input',
              titre: obj.nom,
              sousNom: obj.description || '',
              message: '',
              indice: obj.indice || '',
              direction: '',
              erreur: '',
              objet: obj
            };
          }
        },
        async validerCode() {
          const obj = this.modale.objet;
          if (!obj || this.validationEnCours) return;

          const codePropre = this.codeSaisi.trim();
          if (!/^\d{4}$/.test(codePropre)) {
            this.modale.erreur = 'Saisissez exactement 4 chiffres.';
            return;
          }

          this.validationEnCours = true;
          this.modale.erreur = '';

          try {
            const res = await fetch(`/api/objets/${obj.id}/verifier-code`, {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ code: codePropre })
            });
            const data = await res.json();

            if (!res.ok) {
              this.modale.erreur = data.message || 'Erreur serveur.';
              return;
            }

            if (data.valide) {
              this.debloquesIds.push(obj.id);
              const dir = DESTINATIONS[obj.id] || '';
              if (data.objet_libere) {
                this.ajouterObjetSiAbsent(data.objet_libere);
              }
              if (dir) this.directionCourante = dir;
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: 'Code validé',
                sousNom: obj.nom,
                message: data.objet_libere
                  ? `Nouvel objet débloqué : ${data.objet_libere.nom}.`
                  : 'Étape validée.',
                indice: '',
                direction: dir,
                erreur: '',
                objet: obj
              };
            } else {
              this.modale.erreur = data.message || 'Code incorrect.';
            }
          } catch (err) {
            this.modale.erreur = 'Erreur réseau.';
          } finally {
            this.validationEnCours = false;
          }
        },
        ajouterObjetSiAbsent(nouvelObjet) {
          if (!this.objetsActifs.some(o => o.id === nouvelObjet.id)) {
            this.objetsActifs.push(nouvelObjet);
            this.rendreMarqueurs();
          }
        },
        async enregistrerScore() {
          if (!this.pseudoJoueur || this.scoreSauvegarde) return;
          try {
            const res = await fetch('/api/scores', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({
                pseudo: this.pseudoJoueur,
                score: this.scoreCourant,
                duree_secondes: this.dureeSecondes,
                nb_activations_heatmap: this.nbActivationsHeatmap
              })
            });
            if (res.ok) {
              this.scoreSauvegarde = true;
              await this.chargerScores();
            }
          } catch (err) {
            // Erreur réseau silencieuse sur la sauvegarde
          }
        },
        fermerModale() {
          this.modale.ouverte = false;
        }
      }
    }).mount('#app');
  </script>
</body>
</html>
