-- ============================================================================
-- 1. EXTENSION POSTGIS
-- ============================================================================
CREATE EXTENSION IF NOT EXISTS postgis;

-- Nettoyage préalable (utile pour relancer le script proprement)
DROP TABLE IF EXISTS score CASCADE;
DROP TABLE IF EXISTS objet CASCADE;
DROP TABLE IF EXISTS icone CASCADE;

-- ============================================================================
-- 2. TABLE DES ICÔNES (correspond à la classe Icone du modèle)
-- ============================================================================
CREATE TABLE icone (
    id SERIAL PRIMARY KEY,
    libelle VARCHAR(100) NOT NULL,
    url VARCHAR(255) NOT NULL,
    taille INTEGER[] NOT NULL DEFAULT ARRAY[32, 32],     -- [largeur, hauteur]
    position INTEGER[] NOT NULL DEFAULT ARRAY[16, 32]    -- [x, y] ancre du marqueur
);

-- ============================================================================
-- 3. TABLE DES OBJETS (modèle générique et extensible de 5 à 16 objets)
-- ============================================================================
-- types possibles :
--   'recuperable'      -> s'ajoute à l'inventaire et disparaît de la carte
--   'code'             -> affiche un code à 4 chiffres
--   'bloque_objet'     -> nécessite objet_requis_id dans l'inventaire ; libère objet_libere_id
--   'bloque_code'      -> nécessite code_requis (4 chiffres) ; libère objet_libere_id
--   'final'            -> objet de clôture de la quête
CREATE TABLE objet (
    id SERIAL PRIMARY KEY,
    nom VARCHAR(150) NOT NULL,
    type_objet VARCHAR(30) NOT NULL CHECK (
        type_objet IN ('recuperable', 'code', 'bloque_objet', 'bloque_code', 'final')
    ),
    min_zoom_visible INTEGER NOT NULL DEFAULT 12 CHECK (min_zoom_visible >= 0 AND min_zoom_visible <= 22),
    depart BOOLEAN NOT NULL DEFAULT FALSE,
    est_final BOOLEAN NOT NULL DEFAULT FALSE,
    geom GEOMETRY(Point, 4326) NOT NULL,
    icone_id INTEGER NOT NULL REFERENCES icone(id) ON DELETE RESTRICT,

    -- Attributs spécifiques aux énigmes / codes / enchaînements
    code_secret VARCHAR(4),                                       -- Pour type 'code' (4 chiffres)
    code_requis VARCHAR(4),                                       -- Pour type 'bloque_code' (4 chiffres)
    objet_requis_id INTEGER REFERENCES objet(id) ON DELETE SET NULL, -- Pour type 'bloque_objet'
    objet_libere_id INTEGER REFERENCES objet(id) ON DELETE SET NULL, -- Objet débloqué une fois résolu
    indice TEXT,                                                  -- Indice affiché si bloqué ou non résolu
    description TEXT
);

-- Index spatial pour accélérer les requêtes PostGIS et GeoServer
CREATE INDEX idx_objet_geom ON objet USING GIST (geom);

-- ============================================================================
-- 4. TABLE DES SCORES (Hall of Fame / Top 10)
-- ============================================================================
CREATE TABLE score (
    id SERIAL PRIMARY KEY,
    pseudo VARCHAR(60) NOT NULL,
    score INTEGER NOT NULL CHECK (score >= 0),
    duree_secondes INTEGER NOT NULL DEFAULT 0 CHECK (duree_secondes >= 0),
    nb_activations_heatmap INTEGER NOT NULL DEFAULT 0 CHECK (nb_activations_heatmap >= 0),
    date_enregistrement TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_score_classement ON score (score DESC, duree_secondes ASC);

-- ============================================================================
-- 5. INSERTION DES ICÔNES
-- ============================================================================
INSERT INTO icone (libelle, url, taille, position) VALUES
('Icône Document / Préfecture', '/assets/icons/document.png', ARRAY[36, 36], ARRAY[18, 36]),
('Icône Guichet / Dossier', '/assets/icons/dossier.png', ARRAY[36, 36], ARRAY[18, 36]),
('Icône Attestation / Panthéon', '/assets/icons/attestation.png', ARRAY[36, 36], ARRAY[18, 36]),
('Icône Archives', '/assets/icons/archives.png', ARRAY[36, 36], ARRAY[18, 36]),
('Icône Acte État Civil', '/assets/icons/acte.png', ARRAY[36, 36], ARRAY[18, 36]),
('Icône Coffre / Ministère', '/assets/icons/coffre.png', ARRAY[38, 38], ARRAY[19, 38]),
('Icône Décret Final', '/assets/icons/decret.png', ARRAY[42, 42], ARRAY[21, 42]);

-- ============================================================================
-- 6. INSERTION DES OBJETS DU SCÉNARIO (7 objets : 1 par type + final)
-- ============================================================================
-- Insertion d'abord des objets sans dépendance circulaire sur objet_libere_id,
-- puis mise à jour des liens objet_libere_id.

-- Objet 1 : Code au départ (Préfecture de Paris - Île de la Cité)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    code_secret, description
) VALUES (
    'Liste des justificatifs',
    'code',
    12,
    TRUE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3469, 48.8543), 4326),
    1,
    '1918',
    'Point de départ à la Préfecture de Paris. Indice : Année de l''armistice.'
);

-- Objet 3 : Récupérable, débloqué par l'Objet 2 (Panthéon - 5e arr.)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    description
) VALUES (
    'Attestation d''assimilation civique',
    'recuperable',
    14,
    FALSE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3464, 48.8462), 4326),
    3,
    'Attestation validant votre connaissance de l''histoire et des valeurs de la République.'
);

-- Objet 2 : Bloqué par code au départ (Mairie du 4e arr.) -> libère Objet 3 (id = 2)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    code_requis, objet_libere_id, indice, description
) VALUES (
    'Guichet d''accueil du dossier',
    'bloque_code',
    13,
    TRUE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3568, 48.8565), 4326),
    2,
    '1918',
    2,
    'Entrez le code à 4 chiffres trouvé à la Préfecture de Paris (année de l''armistice).',
    'Dépôt du dossier administratif à la mairie.'
);

-- Objet 5 : Récupérable, débloqué par l'Objet 4 (Quai d'Orsay / Affaires étrangères)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    description
) VALUES (
    'Acte de naissance transcrit',
    'recuperable',
    14,
    FALSE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3133, 48.8617), 4326),
    5,
    'Pièce d''état civil indispensable à la finalisation du dossier de naturalisation.'
);

-- Objet 4 : Bloqué par un objet au départ (Archives de Paris - 19e arr.) -> libère Objet 5 (id = 4)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    objet_requis_id, objet_libere_id, indice, description
) VALUES (
    'Registres d''état civil',
    'bloque_objet',
    13,
    TRUE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3877, 48.8919), 4326),
    4,
    2,
    4,
    'Sélectionnez dans votre inventaire l''« Attestation d''assimilation civique » pour poursuivre.',
    'Consultation des archives et vérification des pièces.'
);

-- Objet 7 : Objet final (Palais de l'Élysée / Décret - 8e arr.)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    description
) VALUES (
    'Décret de naturalisation (JO)',
    'final',
    13,
    FALSE,
    TRUE,
    ST_SetSRID(ST_MakePoint(2.3169, 48.8704), 4326),
    7,
    'Félicitations ! Votre naturalisation française est actée au Journal Officiel.'
);

-- Objet 6 : Bloqué par code au départ (Place Beauvau / Ministère de l'Intérieur) -> libère Objet 7 (id = 6)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    code_requis, objet_libere_id, indice, description
) VALUES (
    'Coffre de validation ministérielle',
    'bloque_code',
    14,
    TRUE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3186, 48.8699), 4326),
    6,
    '1789',
    6,
    'Code à 4 chiffres : année de la Déclaration des droits de l''homme et du citoyen.',
    'Dernière étape administrative avant la signature du décret.'
);

-- ============================================================================
-- 7. DONNÉES INITIALES DU HALL OF FAME (Scores d'exemple)
-- ============================================================================
INSERT INTO score (pseudo, score, duree_secondes, nb_activations_heatmap) VALUES
('Koffi_18M', 1450, 95, 0),
('Awa_Paris', 1220, 140, 1),
('CitoyenRapide', 980, 210, 2);