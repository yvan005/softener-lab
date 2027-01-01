// Catalogue tarifaire Softener Lab
// Prix indicatifs en euros HT, à partir de.
// Les prix affichés ne constituent pas un devis définitif.

const N = '\u00A0';
const PRINT = 'Impression non comprise.';

const price = (amount, unit = '') =>
  typeof amount === 'string'
    ? amount
    : `À partir de ${amount}${N}€ HT${unit ? ` / ${unit}` : ''}`;

const packages = (essential, business, premium, unit = '') => ({
  packages: {
    Essentiel: price(essential, unit),
    Business: price(business, unit),
    Premium: price(premium, unit),
  },
});

const offer = (label, essential, business, premium, unit = '') => ({
  label,
  ...packages(essential, business, premium, unit),
});

export const SERVICE_PRICING = {
  // FORMATIONS — prix par participant
  'Formation Bureautique': packages(200, 350, 550, 'personne'),
  'Formation Cybersécurité': packages(200, 400, 700, 'personne'),
  'Formation Graphique & Design': packages(250, 450, 750, 'personne'),
  'Formation Programmation Python': packages(350, 650, 1000, 'personne'),
  'Formation SEO International': packages(550, 900, 1400, 'personne'),

  // DESIGN & INFOGRAPHIE
  'Design graphique': {
    note: PRINT,
    offers: [
      offer('Identité visuelle', 500, 900, 1500),
      offer('Mise en page', 90, 120, 'Sur devis', 'page'),
      offer('Supports imprimés', 120, 250, 400),
      offer('Charte graphique', 900, 1200, 1800),
    ],
  },
  'Design web / UX-UI': packages(600, 1000, 1800),
  'Design réseaux sociaux': {
    note: 'Essentiel : 1 visuel. Business : 5 visuels. Premium : 10 visuels.',
    offers: [
      offer('Pack réseaux sociaux', 120, 500, 900),
    ],
  },
  'Motion design': packages(600, 900, 1500),
  'Illustration': packages(180, 300, 500),
  'Design de packaging': { ...packages(400, 700, 1200), note: PRINT },
  "Design d'espace / intérieur": packages(250, 500, 900),

  // DÉVELOPPEMENT
  'Applications web': packages(1500, 3500, 7000),
  'Applications mobiles': packages(2500, 5000, 10000),
  'Logiciels métier': packages(3500, 7000, 15000),

  // CYBERSÉCURITÉ
  'Audit de sécurité': packages(1200, 2500, 4500),
  "Test d'intrusion": packages(2000, 4000, 7500),
  'Conseil et stratégie': packages(350, 500, 750, 'jour'),
  'Formation et sensibilisation': packages(400, 700, 1200, 'session'),
  'Sécurité réseau': packages(700, 1500, 3000),
  'Réponse à incident': packages(450, 650, 900, 'jour'),
  'Sécurité cloud': packages(700, 1500, 3000),
  'Sécurité des applications': packages(1000, 2500, 5000),

  // FLYERS & TEMPLATES — personnalisation d'un modèle
  'Modèle Événementiel': { ...packages(40, 90, 180), note: PRINT },
  'Modèle Promotion': { ...packages(40, 90, 180), note: PRINT },
  'Modèle Annonces': { ...packages(40, 90, 180), note: PRINT },
  'Modèle Recrutement': { ...packages(40, 90, 180), note: PRINT },
  'Modèle Associatif': { ...packages(40, 90, 180), note: PRINT },
  'Modèle Restaurant / Menu': { ...packages(60, 120, 220), note: PRINT },
  'Modèle Informatif / Éducatif': { ...packages(40, 90, 180), note: PRINT },
  'Modèle Politique': { ...packages(40, 90, 180), note: PRINT },
  'Modèle Invitation': { ...packages(40, 90, 180), note: PRINT },
  'Modèle Coupon / Réduction': { ...packages(40, 90, 180), note: PRINT },
};

/** Convertit une valeur de select en nom de service. */
export const serviceName = (value) => {
  const v = String(value || '');
  return v.includes('|') ? v.slice(v.indexOf('|') + 1) : v;
};
