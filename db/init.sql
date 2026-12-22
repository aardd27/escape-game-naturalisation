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
    taille INTEGER[] NOT NULL DEFAULT ARRAY[52, 52],     -- [largeur, hauteur]
    position INTEGER[] NOT NULL DEFAULT ARRAY[26, 52]    -- [x, y] ancre en bas au centre
);

-- ============================================================================
-- 3. TABLE DES OBJETS (modèle générique et extensible de 5 à 16 objets)
-- ============================================================================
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
    code_secret VARCHAR(4),
    code_requis VARCHAR(4),
    objet_requis_id INTEGER REFERENCES objet(id) ON DELETE SET NULL,
    objet_libere_id INTEGER REFERENCES objet(id) ON DELETE SET NULL,
    indice TEXT,
    description TEXT
);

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
-- 5. INSERTION DES ICÔNES (agrandies pour une meilleure lisibilité sur carte)
-- ============================================================================
INSERT INTO icone (libelle, url, taille, position) VALUES
('Icône Document / Préfecture', '/assets/icons/document.png', ARRAY[52, 52], ARRAY[26, 52]),
('Icône Guichet / Dossier', '/assets/icons/dossier.png', ARRAY[52, 52], ARRAY[26, 52]),
('Icône Attestation / Panthéon', '/assets/icons/attestation.png', ARRAY[52, 52], ARRAY[26, 52]),
('Icône Archives', '/assets/icons/archives.png', ARRAY[52, 52], ARRAY[26, 52]),
('Icône Acte État Civil', '/assets/icons/acte.png', ARRAY[52, 52], ARRAY[26, 52]),
('Icône Coffre / Ministère', '/assets/icons/coffre.png', ARRAY[56, 56], ARRAY[28, 56]),
('Icône Décret Final', '/assets/icons/decret.png', ARRAY[64, 64], ARRAY[32, 64]);

-- ============================================================================
-- 6. INSERTION DES OBJETS DU SCÉNARIO (7 objets : IDs réels 1 à 7)
-- ============================================================================

-- ID 1 : Code au départ (Préfecture de Paris - Île de la Cité)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    code_secret, indice, description
) VALUES (
    'Préfecture de Paris',
    'code',
    13,
    TRUE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3469, 48.8543), 4326),
    1,
    '1918',
    'Année de l''armistice de 14-18.',
    'Obtention de la liste des justificatifs.'
);

-- ID 2 : Récupérable, débloqué par l'ID 3 (Panthéon - 5e arr.)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    description
) VALUES (
    'Attestation d''assimilation civique',
    'recuperable',
    18,
    FALSE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3464, 48.8462), 4326),
    3,
    'Valide vos connaissances sur l''histoire et les valeurs de la République.'
);

-- ID 3 : Bloqué par code au départ (Mairie du 4e arr.) -> libère ID 2
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    code_requis, objet_libere_id, indice, description
) VALUES (
    'Mairie du 4e arrondissement',
    'bloque_code',
    18,
    TRUE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3568, 48.8565), 4326),
    2,
    '1918',
    2,
    'Code à 4 chiffres lié à la Préfecture de Paris.',
    'Dépôt du dossier administratif.'
);

-- ID 4 : Récupérable, débloqué par l'ID 5 (Quai d'Orsay - 7e arr.)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    description
) VALUES (
    'Acte de naissance transcrit',
    'recuperable',
    18,
    FALSE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3133, 48.8617), 4326),
    5,
    'Pièce d''état civil validée pour finaliser votre dossier.'
);

-- ID 5 : Bloqué par objet au départ (Archives de Paris - 19e arr.) -> requiert ID 2, libère ID 4
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    objet_requis_id, objet_libere_id, indice, description
) VALUES (
    'Archives de Paris',
    'bloque_objet',
    16,
    TRUE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3877, 48.8919), 4326),
    4,
    2,
    4,
    'Sélectionnez l''attestation civique dans l''inventaire.',
    'Vérification des registres d''état civil.'
);

-- ID 6 : Objet final, débloqué par l'ID 7 (Palais de l'Élysée - 8e arr.)
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    description
) VALUES (
    'Décret de naturalisation (JO)',
    'final',
    18,
    FALSE,
    TRUE,
    ST_SetSRID(ST_MakePoint(2.3169, 48.8704), 4326),
    7,
    'Paru au Journal Officiel. Vous êtes naturalisé(e) !'
);

-- ID 7 : Bloqué par code au départ (Ministère de l'Intérieur - 8e arr.) -> libère ID 6
INSERT INTO objet (
    nom, type_objet, min_zoom_visible, depart, est_final, geom, icone_id,
    code_requis, objet_libere_id, indice, description
) VALUES (
    'Ministère de l''Intérieur (Place Beauvau)',
    'bloque_code',
    16,
    TRUE,
    FALSE,
    ST_SetSRID(ST_MakePoint(2.3186, 48.8699), 4326),
    6,
    '1789',
    6,
    'Année de la Déclaration des droits de l''homme et du citoyen.',
    'Validation finale avant signature du décret.'
);

-- ============================================================================
-- 7. DONNÉES INITIALES DU HALL OF FAME (Scores d'exemple)
-- ============================================================================
INSERT INTO score (pseudo, score, duree_secondes, nb_activations_heatmap) VALUES
('Koffi_18M', 1450, 95, 0),
('Awa_Paris', 1220, 140, 1),
('CitoyenRapide', 980, 210, 2);
