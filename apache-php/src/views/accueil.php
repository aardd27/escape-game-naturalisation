<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Naturalisation — Escape Game Géographique</title>
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; font-family: system-ui, -apple-system, sans-serif; height: 100vh; overflow: hidden; }
    #app { display: flex; width: 100%; height: 100vh; }
    #map { flex: 1; height: 100%; }
    aside {
      width: 360px;
      padding: 16px;
      overflow-y: auto;
      border-left: 1px solid #ddd;
      background: #fafafa;
    }
    h2, h3 { margin: 12px 0 8px; }
    .subtitle { margin: 0 0 8px; color: #475569; font-size: 0.92rem; font-weight: 500; }
    .hud { display: flex; justify-content: space-between; gap: 8px; background: #fff; padding: 10px; border-radius: 6px; border: 1px solid #e5e7eb; }
    .item {
      padding: 8px 10px;
      border: 1px solid #cbd5e1;
      border-radius: 6px;
      margin-bottom: 8px;
      cursor: pointer;
      background: #fff;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .item img { width: 24px; height: 24px; object-fit: contain; }
    .item.selected { border-color: #1d4ed8; background: #eff6ff; font-weight: 600; }
    .modal {
      position: fixed;
      inset: 0;
      background: rgba(0, 0, 0, 0.5);
      display: flex;
      align-items: center;
      justify-content: center;
      z-index: 2000;
    }
    .modal-box {
      background: #fff;
      padding: 20px;
      border-radius: 8px;
      width: 380px;
      max-width: 92vw;
      box-shadow: 0 10px 30px rgba(0, 0, 0, 0.25);
    }
    .modal-box input {
      width: 100%;
      padding: 8px 10px;
      margin: 8px 0;
      border: 1px solid #cbd5e1;
      border-radius: 6px;
    }
    .error-msg { color: #b91c1c; font-size: 0.9rem; margin: 6px 0; }
    .modal-actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; }
    button { padding: 8px 12px; border-radius: 6px; border: 1px solid #cbd5e1; background: #fff; cursor: pointer; }
    button.primary { background: #1d4ed8; color: #fff; border-color: #1d4ed8; }
  </style>
</head>
<body>
  <div id="app">
    <div id="map"></div>

    <aside>
      <h2>Procédure de Naturalisation</h2>
      <p style="margin-top:0; color:#475569; font-size:0.9rem;">
        Défi : boucler votre dossier avant 5 ans, le plus vite possible.
      </p>

      <div class="hud">
        <div><strong>Temps :</strong> {{ dureeSecondes }} s</div>
        <div><strong>Score :</strong> {{ scoreCourant }} pts</div>
      </div>

      <label style="display:flex; align-items:center; gap:8px; margin:12px 0; cursor:pointer;">
        <input type="checkbox" v-model="tricheActive" @change="toggleHeatmap" />
        Carte de chaleur (triche WMS)
      </label>

      <h3>Inventaire</h3>
      <div v-if="inventaire.length === 0" style="color:#64748b; font-size:0.9rem;">
        Aucun objet récupéré.
      </div>
      <div
        v-for="obj in inventaire"
        :key="obj.id"
        class="item"
        :class="{ selected: objetSelectionneId === obj.id }"
        @click="objetSelectionneId = obj.id"
      >
        <img v-if="obj.icone && obj.icone.url" :src="obj.icone.url" :alt="obj.nom" />
        <span>{{ obj.nom }}</span>
      </div>

      <h3>Hall of Fame (Top 10)</h3>
      <ol style="padding-left:20px; margin:0;">
        <li v-for="s in topScores" :key="s.id" style="margin-bottom:4px;">
          <strong>{{ s.pseudo }}</strong> — {{ s.score }} pts ({{ s.duree_secondes }}s)
        </li>
      </ol>
    </aside>

    <div v-if="modale.ouverte" class="modal" @click.self="fermerModale">
      <div class="modal-box">
        <h3 style="margin-top:0;">{{ modale.titre }}</h3>
        <p v-if="modale.sousNom" class="subtitle">{{ modale.sousNom }}</p>
        <p>{{ modale.message }}</p>
        <p v-if="modale.indice" style="background:#f1f5f9; padding:8px; border-radius:6px;">
          <strong>Indice :</strong> {{ modale.indice }}
        </p>

        <div v-if="modale.type === 'code_input'">
          <input
            v-model="codeSaisi"
            maxlength="4"
            placeholder="Saisissez le code à 4 chiffres"
            @keyup.enter="validerCode"
          />
          <p v-if="modale.erreur" class="error-msg">{{ modale.erreur }}</p>
          <button class="primary" :disabled="validationEnCours" @click="validerCode">
            {{ validationEnCours ? 'Vérification...' : 'Valider le code' }}
          </button>
        </div>

        <div v-if="modale.type === 'fin'">
          <input v-model="pseudoFinal" maxlength="60" placeholder="Votre pseudo" />
          <button class="primary" @click="enregistrerScore">Enregistrer mon score</button>
        </div>

        <div class="modal-actions">
          <button @click="fermerModale">Fermer</button>
        </div>
      </div>
    </div>
  </div>

  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="https://unpkg.com/vue@3/dist/vue.global.prod.js"></script>
  <script>
    const { createApp } = Vue;

    createApp({
      data() {
        return {
          map: null,
          markersLayer: null,
          heatmapLayer: null,
          tricheActive: false,
          nbActivationsHeatmap: 0,
          objetsActifs: [],
          recuperesIds: [],
          objetSelectionneId: null,
          topScores: [],
          dureeSecondes: 0,
          timerId: null,
          partieTerminee: false,
          codeSaisi: '',
          pseudoFinal: '',
          validationEnCours: false,
          modale: {
            ouverte: false,
            type: 'info',
            titre: '',
            sousNom: '',
            message: '',
            indice: '',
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

        this.timerId = setInterval(() => {
          if (!this.partieTerminee) this.dureeSecondes += 1;
        }, 1000);

        await this.chargerScores();
        await this.chargerObjetsDepart();
      },
      beforeUnmount() {
        clearInterval(this.timerId);
      },
      methods: {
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
              iconUrl: obj.icone.url,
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
              this.modale = {
                ouverte: true,
                type: 'fin',
                titre: 'Défi réussi !',
                sousNom: obj.sous_nom || '',
                message: `Score final : ${this.scoreCourant} pts en ${this.dureeSecondes} s.`,
                indice: '',
                erreur: '',
                objet: obj
              };
            } else {
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: obj.nom,
                sousNom: obj.sous_nom || '',
                message: obj.description || 'Objet ajouté à votre inventaire.',
                indice: '',
                erreur: '',
                objet: obj
              };
            }
            return;
          }

          if (obj.type_objet === 'code') {
            this.modale = {
              ouverte: true,
              type: 'info',
              titre: obj.nom,
              sousNom: obj.sous_nom || '',
              message: 'Un code secret à 4 chiffres est à découvrir pour poursuivre votre démarche.',
              indice: 'Indice : l’année de l’armistice de la Première Guerre mondiale.',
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
            if (!res.ok) {
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: obj.nom,
                sousNom: obj.sous_nom || '',
                message: 'Impossible de vérifier le déblocage pour le moment.',
                indice: obj.indice || '',
                erreur: '',
                objet: obj
              };
              return;
            }
            const data = await res.json();

            if (data.debloque && data.objet_libere) {
              this.ajouterObjetSiAbsent(data.objet_libere);
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: 'Débloqué !',
                sousNom: '',
                message: `Nouvel objet disponible : ${data.objet_libere.nom}`,
                indice: '',
                erreur: '',
                objet: obj
              };
            } else {
              const requis = data.objet_requis ? data.objet_requis.nom : 'un objet spécifique';
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: obj.nom,
                sousNom: obj.sous_nom || '',
                message: `Sélectionnez dans l'inventaire : ${requis}`,
                indice: data.indice || '',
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
              sousNom: obj.sous_nom || '',
              message: obj.description || 'Entrez le code à 4 chiffres.',
              indice: obj.indice || '',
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
            this.modale.erreur = 'Veuillez saisir un code à 4 chiffres.';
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
              this.modale.erreur = data.message || 'Erreur serveur lors de la validation.';
              return;
            }

            if (data.valide) {
              if (data.objet_libere) {
                this.ajouterObjetSiAbsent(data.objet_libere);
              }
              this.modale = {
                ouverte: true,
                type: 'info',
                titre: 'Code validé !',
                sousNom: obj.nom,
                message: data.objet_libere
                  ? `Nouvel objet débloqué : ${data.objet_libere.nom}`
                  : 'Étape validée.',
                indice: '',
                erreur: '',
                objet: obj
              };
            } else {
              this.modale.erreur = data.message || 'Code incorrect.';
            }
          } catch (err) {
            this.modale.erreur = 'Erreur réseau lors de la vérification du code.';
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
          if (!this.pseudoFinal.trim()) return;
          const res = await fetch('/api/scores', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              pseudo: this.pseudoFinal.trim(),
              score: this.scoreCourant,
              duree_secondes: this.dureeSecondes,
              nb_activations_heatmap: this.nbActivationsHeatmap
            })
          });
          if (res.ok) {
            await this.chargerScores();
            this.fermerModale();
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
