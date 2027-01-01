import './style.css';
import { renderHeader } from './components/header.js';
import { renderFooter } from './components/footer.js';
import { mountHeroBackground } from './components/hero-bg.js';
import { SERVICE_PRICING, serviceName } from './data/pricing.js';
import { mountBackToTop } from './components/back-to-top.js';
import { initI18n, refreshTranslations, getCurrentLang } from './i18n/i18n.js';
import { translations } from './i18n/translations.js';

function mountLayout() {
  const headerMount = document.getElementById('site-header');
  const footerMount = document.getElementById('site-footer');
  if (headerMount) headerMount.innerHTML = renderHeader();
  if (footerMount) footerMount.innerHTML = renderFooter();
}

function initNavDropdowns() {
  const supportsHover = window.matchMedia('(hover: hover) and (pointer: fine)').matches;

  document.querySelectorAll('.nav-item').forEach((item) => {
    const btn = item.querySelector('button');
    if (!btn) return;

    const open = () => {
      document.querySelectorAll('.nav-item.open').forEach((o) => {
        if (o !== item) {
          o.classList.remove('open');
          o.querySelector('button')?.setAttribute('aria-expanded', 'false');
        }
      });
      item.classList.add('open');
      btn.setAttribute('aria-expanded', 'true');
    };
    const close = () => {
      item.classList.remove('open');
      btn.setAttribute('aria-expanded', 'false');
    };

    // Le survol n'ouvre le menu que sur les appareils avec une vraie souris.
    // Sur tactile, le premier tap simule un mouseenter, ce qui obligerait
    // à taper deux fois avant que le clic ne soit pris en compte.
    if (supportsHover) {
      item.addEventListener('mouseenter', open);
      item.addEventListener('mouseleave', close);
    }
    btn.addEventListener('click', () => {
      item.classList.contains('open') ? close() : open();
    });
  });

  document.addEventListener('click', (e) => {
    if (!e.target.closest('.nav-item')) {
      document.querySelectorAll('.nav-item.open').forEach((o) => {
        o.classList.remove('open');
        o.querySelector('button')?.setAttribute('aria-expanded', 'false');
      });
    }
  });
}

function initMobileMenu() {
  const burger = document.getElementById('burger-toggle');
  const navLinks = document.querySelector('.nav-links');
  if (!burger || !navLinks) return;

  burger.addEventListener('click', () => {
    const isOpen = navLinks.classList.toggle('mobile-open');
    burger.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    if (!isOpen) {
      document.querySelectorAll('.nav-item.open').forEach((o) => o.classList.remove('open'));
    }
  });

  // Ferme le panneau mobile si on clique en dehors, ou si on redimensionne vers desktop
  document.addEventListener('click', (e) => {
    if (!e.target.closest('.nav-links') && !e.target.closest('#burger-toggle')) {
      navLinks.classList.remove('mobile-open');
      burger.setAttribute('aria-expanded', 'false');
    }
  });
  window.addEventListener('resize', () => {
    if (window.innerWidth > 1000) {
      navLinks.classList.remove('mobile-open');
      burger.setAttribute('aria-expanded', 'false');
    }
  });
}

// Boutons d'action (« Nous contacter ») : un membre connecté voit « Demander un devis » à la place, un visiteur non
// inscrit voit « Nous contacter ». Le libellé membre est porté par data-member-label dans le HTML ; le dernier état connu
// est gardé dans localStorage pour éviter de voir le mauvais libellé le temps de l'appel à /session-status.php.
const MEMBER_FLAG = 'sl_member';
function applyMemberCtas(isMember) {
  document.querySelectorAll('[data-member-label]').forEach((el) => {
    if (!el.dataset.guestLabel) el.dataset.guestLabel = el.textContent;
    el.textContent = isMember ? el.dataset.memberLabel : el.dataset.guestLabel;
  });
}

async function syncAccountMenu() {
  const avatar = document.getElementById('account-avatar');
  const nameEl = document.getElementById('account-name');
  const menu = document.getElementById('account-nav-menu');

  let data = null;
  try {
    const res = await fetch('/session-status.php', { credentials: 'same-origin' });
    data = await res.json();
  } catch (e) {
    // Si l'appel échoue, on garde l'icône et le menu par défaut (visiteur non connecté).
    return;
  }

  const isMember = Boolean(data && data.loggedIn);
  try {
    if (isMember) localStorage.setItem(MEMBER_FLAG, '1');
    else localStorage.removeItem(MEMBER_FLAG);
  } catch (e) {
    /* stockage indisponible (navigation privée…) : sans conséquence */
  }
  applyMemberCtas(isMember);

  if (avatar && nameEl && menu && data && data.loggedIn) {
    const firstName = (data.name || '').split(' ')[0] || 'Mon compte';
    const initial = firstName.charAt(0).toUpperCase();
    const dict = translations[getCurrentLang()] || translations.fr;

    // textContent (et non innerHTML) : le nom vient de l'utilisateur, il ne doit jamais être interprété comme du HTML.
    const initialEl = document.createElement('span');
    initialEl.className = 'account-initial';
    initialEl.textContent = initial;
    avatar.replaceChildren(initialEl);
    avatar.classList.add('account-avatar--active');
    nameEl.textContent = firstName;
    menu.innerHTML = `
      <a href="/dashboard.php">${dict.nav.monEspace}</a>
      <a href="/orders.php">${dict.nav.mesCommandes || 'Mes commandes'}</a>
      <a href="/notifications.php">${dict.nav.notifications || 'Notifications'}</a>
      <a href="/profile.php">${dict.nav.monProfil || 'Mon profil'}</a>
      ${data.isAdmin ? `<a href="/admin.php">${dict.nav.administration || 'Administration'}</a>` : ''}
      <a href="/logout.php">${dict.nav.seDeconnecter}</a>
    `;
  }

  prefillContactUser(data);
}

function prefillContactUser(data) {
  const form = document.getElementById('contact-form');
  if (!form || !data || !data.loggedIn) return;

  const nameInput = document.getElementById('name');
  const emailInput = document.getElementById('email');
  if (nameInput && !nameInput.value) nameInput.value = data.name || '';
  if (emailInput && !emailInput.value) emailInput.value = data.email || '';
}

function prefillContactService() {
  const select = document.getElementById('service');
  if (!select) return;

  const params = new URLSearchParams(window.location.search);
  const wanted = params.get('service');
  if (!wanted) return;

  const matches = Array.from(select.options).some((o) => o.value === wanted);
  if (matches) select.value = wanted;

}

// Tarif indicatif d'un service (src/data/pricing.js), affiché dans le formulaire dès qu'un service est
// choisi : formulaire de contact ET « Passer une commande » de l'espace membre (le bloc est créé ici,
// sous le champ « service »). Si le service compte plusieurs prestations, un choix « Prestation » apparaît.
// Les champs `offre` et `tarif` sont envoyés au serveur, qui les ajoute en tête du message (pas dans le texte du client).
function initServiceOffers() {
  const service = document.getElementById('service');
  if (!service) return;

  const anchor = service.closest('.form-row') || service.parentElement;
  const row = document.createElement('div');
  row.className = 'form-row';
  row.id = 'offer-row';
  row.hidden = true;

  row.innerHTML = `
    <div class="offer-pick" hidden>
      <label for="offre">Prestation</label>
      <select id="offre" name="offre"></select>
    </div>
    <div class="form-row" id="package-pick" hidden>
      <label for="formule">Formule</label>
      <select id="formule" name="formule">
        <option value="">— Choisir une formule —</option>
        <option value="Essentiel">Essentiel</option>
        <option value="Business">Business</option>
        <option value="Premium">Premium</option>
      </select>
    </div>
    <p class="offer-price" id="offer-price" aria-live="polite"></p>
    <p class="form-hint" id="offer-hint"></p>
    <input type="hidden" id="tarif" name="tarif">`;

  anchor.after(row);

  const pick = row.querySelector('.offer-pick');
  const offerSelect = row.querySelector('#offre');
  const packagePick = row.querySelector('#package-pick');
  const formulaSelect = row.querySelector('#formule');
  const priceLine = row.querySelector('#offer-price');
  const hint = row.querySelector('#offer-hint');
  const tarif = row.querySelector('#tarif');

  const params = new URLSearchParams(window.location.search);
  const formElement = service.closest('form');
  let wantedOffer = formElement?.dataset.initialOffer || params.get('offre');
  let wantedFormula = formElement?.dataset.initialFormula || params.get('formule');

  const showPrice = (value) => {
    tarif.value = value || '';
    priceLine.textContent = value
      ? `Tarif indicatif : ${value}`
      : 'Choisissez une prestation et une formule pour voir le tarif indicatif.';
    priceLine.classList.toggle('is-set', Boolean(value));
  };

  const render = () => {
    const entry = SERVICE_PRICING[serviceName(service.value)];

    offerSelect.innerHTML = '';
    formulaSelect.value = '';
    tarif.value = '';

    if (!entry) {
      row.hidden = true;
      showPrice('');
      return;
    }

    row.hidden = false;
    hint.textContent =
      `Prix en euros HT. ${entry.note ? `${entry.note} ` : ''}` +
      'Un devis précis est établi selon le périmètre de votre projet.';

    let selectedOffer = entry;

    if (entry.offers && entry.offers.length) {
      pick.hidden = entry.offers.length === 1;
      entry.offers.forEach((item) => {
        offerSelect.add(new Option(item.label, item.label));
      });

      const matchingOffer = entry.offers.find(
        (item) => item.label === wantedOffer
      );

      offerSelect.value = matchingOffer
        ? matchingOffer.label
        : entry.offers[0].label;

      selectedOffer = entry.offers.find(
        (item) => item.label === offerSelect.value
      ) || entry;
    } else {
      pick.hidden = true;
    }

    wantedOffer = null;

    const availablePackages = selectedOffer.packages || entry.packages;

    if (availablePackages) {
      packagePick.hidden = false;

      const availableFormulas = Object.keys(availablePackages);
      const restoredFormula = availableFormulas.includes(wantedFormula)
        ? wantedFormula
        : availableFormulas.includes('Essentiel')
          ? 'Essentiel'
          : (availableFormulas[0] || '');

      formulaSelect.value = restoredFormula;
      wantedFormula = null;
      showPrice(availablePackages[restoredFormula] || '');
    } else {
      packagePick.hidden = true;
      wantedFormula = null;
      showPrice(selectedOffer.price || entry.price || '');
    }
  };

  service.addEventListener('change', render);

  offerSelect.addEventListener('change', () => {
    const entry = SERVICE_PRICING[serviceName(service.value)];
    const selected = entry?.offers?.find(
      (item) => item.label === offerSelect.value
    );

    const availablePackages = selected?.packages || entry?.packages;

    if (availablePackages) {
      formulaSelect.value = '';
      showPrice('');
    } else {
      showPrice(selected?.price || '');
    }
  });

  formulaSelect.addEventListener('change', () => {
    const entry = SERVICE_PRICING[serviceName(service.value)];
    const selected = entry?.offers?.find(
      (item) => item.label === offerSelect.value
    );
    const availablePackages = selected?.packages || entry?.packages;

    showPrice(availablePackages?.[formulaSelect.value] || '');
  });

  render();
}

function initPriceBands() {
  document.querySelectorAll('[data-price-band]').forEach((band) => {
    let catalog;

    try {
      catalog = JSON.parse(band.dataset.priceCatalog || '{}');
    } catch (error) {
      console.error('Catalogue tarifaire invalide :', error);
      return;
    }

    const service = band.dataset.priceService || '';
    const offerControl = band.querySelector('[data-price-offer]');
    const formulaSelect = band.querySelector('[data-price-formula]');
    const priceValue = band.querySelector('[data-price-value]');
    const contactLink = band.querySelector('[data-price-link]');

    if (!offerControl || !formulaSelect || !priceValue || !contactLink) return;

    const getSelectedOffer = () => {
      const label = offerControl.value;
      return (catalog.offers || []).find((item) => item.label === label) || catalog;
    };

    const updateFormulaOptions = (preferred = '') => {
      const selectedOffer = getSelectedOffer();
      const packages = selectedOffer.packages || catalog.packages || {};
      const names = Object.keys(packages);
      const current = preferred || formulaSelect.value;
      const next = names.includes(current)
        ? current
        : names.includes('Essentiel') ? 'Essentiel' : (names[0] || '');

      formulaSelect.replaceChildren();

      names.forEach((name) => {
        const option = document.createElement('option');
        option.value = name;
        option.textContent = name;
        option.selected = name === next;
        formulaSelect.appendChild(option);
      });
    };

    const updateCard = () => {
      const selectedOffer = getSelectedOffer();
      const packages = selectedOffer.packages || catalog.packages || {};
      const formula = formulaSelect.value;
      const price = packages[formula] || 'Tarif sur devis';

      priceValue.textContent = price;

      const params = new URLSearchParams({ service });

      if (offerControl.value) {
        params.set('offre', offerControl.value);
      }

      if (formula) {
        params.set('formule', formula);
      }

      contactLink.href = `/contact.html?${params.toString()}`;
    };

    offerControl.addEventListener('change', () => {
      updateFormulaOptions('Essentiel');
      updateCard();
    });

    formulaSelect.addEventListener('change', updateCard);

    updateFormulaOptions(formulaSelect.value);
    updateCard();
  });
}

function mountContactForm() {
  const form = document.getElementById('contact-form');
  if (!form) return;

  const feedback = document.getElementById('contact-feedback');
  const button = form.querySelector('button[type="submit"]');
  const defaultLabel = button ? button.textContent : '';

  form.addEventListener('submit', async (e) => {
    e.preventDefault();

    if (feedback) {
      feedback.hidden = true;
      feedback.className = 'form-feedback';
      feedback.textContent = '';
    }
    if (button) {
      button.disabled = true;
      button.textContent = 'Envoi en cours…';
    }

    try {
      // Récupération d'un jeton CSRF lié à la session du visiteur.
      const tokenResponse = await fetch('/contact-token.php', {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
      });

      const tokenData = await tokenResponse.json();

      if (!tokenResponse.ok || !tokenData.success || !tokenData.csrf_token) {
        throw new Error('Impossible de vérifier la session.');
      }

      // Ajout du jeton aux données du formulaire.
      const formData = new FormData(form);
      formData.set('csrf_token', tokenData.csrf_token);

      const response = await fetch('/contact.php', {
        method: 'POST',
        credentials: 'same-origin',
        body: formData,
      });

      const data = await response.json();

      if (data.success) {
        form.reset();
        if (feedback) {
          feedback.hidden = false;
          feedback.className = 'form-feedback is-success';
          feedback.textContent = data.message || "Merci, votre message a bien été envoyé. On revient vers vous sous 48 heures.";
        }
      } else {
        const errors = Array.isArray(data.errors) && data.errors.length
          ? data.errors.join(' ')
          : "Une erreur est survenue. Merci de réessayer.";
        if (feedback) {
          feedback.hidden = false;
          feedback.className = 'form-feedback is-error';
          feedback.textContent = errors;
        }
      }
    } catch (err) {
      if (feedback) {
        feedback.hidden = false;
        feedback.className = 'form-feedback is-error';
        feedback.textContent = "Impossible d'envoyer le message pour le moment. Réessayez dans un instant.";
      }
    } finally {
      if (button) {
        button.disabled = false;
        button.textContent = defaultLabel;
      }
    }
  });
}

const EYE_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M1.5 12S5 5 12 5s10.5 7 10.5 7-3.5 7-10.5 7S1.5 12 1.5 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
const EYE_OFF_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.9 10.9 0 0 1 12 5c7 0 10.5 7 10.5 7a13.4 13.4 0 0 1-3.1 4"/><path d="M6.6 6.6C3.4 8.5 1.5 12 1.5 12s3.5 7 10.5 7c1.3 0 2.5-.2 3.6-.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';

function initPasswordToggles() {
  document.querySelectorAll('input[type="password"]').forEach((input) => {
    if (input.closest('.password-field')) return; // déjà traité

    const wrapper = document.createElement('div');
    wrapper.className = 'password-field';
    input.parentNode.insertBefore(wrapper, input);
    wrapper.appendChild(input);

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'password-toggle';
    btn.setAttribute('aria-label', 'Afficher le mot de passe');
    btn.setAttribute('aria-pressed', 'false');
    btn.tabIndex = 0;
    btn.innerHTML = EYE_ICON;
    wrapper.appendChild(btn);

    btn.addEventListener('click', () => {
      const willShow = input.type === 'password';
      input.type = willShow ? 'text' : 'password';
      btn.setAttribute('aria-pressed', willShow ? 'true' : 'false');
      btn.setAttribute('aria-label', willShow ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
      btn.innerHTML = willShow ? EYE_OFF_ICON : EYE_ICON;
    });
  });
}

/* --- Cloche de notifications (header) --- */

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str ?? '';
  return div.innerHTML;
}

function renderNotifItems(items) {
  const list = document.getElementById('notif-list');
  if (!list) return;

  if (!items || items.length === 0) {
    list.innerHTML = '<p class="notif-empty">Aucune notification.</p>';
    return;
  }

  list.innerHTML = items.map((n) => `
    <button type="button" class="notif-item${n.isRead ? '' : ' is-unread'}" data-id="${n.id}" data-link="${n.link ? escapeHtml(n.link) : ''}">
      <span class="notif-item__title">${escapeHtml(n.title)}</span>
      <span class="notif-item__msg">${escapeHtml(n.message)}</span>
      <span class="notif-item__time">${escapeHtml(n.timeAgo)}</span>
    </button>
  `).join('');
}

async function notifAction(action, extra) {
  const body = new URLSearchParams({ action, ...extra });
  try {
    const res = await fetch('/notifications-status.php', { method: 'POST', credentials: 'same-origin', body });
    return await res.json();
  } catch (e) {
    return null;
  }
}

async function refreshNotifications() {
  const navItem = document.getElementById('notif-nav-item');
  const badge = document.getElementById('notif-badge');
  if (!navItem || !badge) return;

  let data = null;
  try {
    const res = await fetch('/notifications-status.php', { credentials: 'same-origin' });
    data = await res.json();
  } catch (e) {
    return;
  }

  if (!data || !data.loggedIn) {
    navItem.hidden = true;
    return;
  }

  navItem.hidden = false;
  if (data.count > 0) {
    badge.hidden = false;
    badge.textContent = data.count > 9 ? '9+' : String(data.count);
  } else {
    badge.hidden = true;
  }
  renderNotifItems(data.items);
}

// Vignettes vidéo des galeries (vite-plugin-gallery.js) : lecture silencieuse en boucle quand la vignette est
// visible, pause hors écran. Pas de lecture automatique en mode « réduction des animations » ni en économie de
// données : l'image d'aperçu reste affichée et un clic sur la vignette lance / arrête la vidéo.
function initGalleryVideos() {
  const videos = document.querySelectorAll('.portfolio-bento video');
  if (!videos.length) return;

  const setPlaying = (video, on) => video.closest('.p-tile').classList.toggle('is-playing', on);
  const play = (video) => {
    const started = video.play();
    if (started && started.catch) started.catch(() => setPlaying(video, false));
    setPlaying(video, true);
  };
  const pause = (video) => {
    video.pause();
    setPlaying(video, false);
  };

  videos.forEach((video) => {
    video.closest('.p-tile').addEventListener('click', () => (video.paused ? play(video) : pause(video)));
  });

  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const saveData = Boolean(navigator.connection && navigator.connection.saveData);
  if (reduceMotion || saveData || !('IntersectionObserver' in window)) return;

  const observer = new IntersectionObserver(
    (entries) => entries.forEach((e) => (e.isIntersecting ? play(e.target) : pause(e.target))),
    { threshold: 0.5 }
  );
  videos.forEach((video) => observer.observe(video));
}

// Parallax des galeries « développement » (data-parallax="web|phones|stack", posé par vite-plugin-gallery.js) :
// chaque vignette se décale un peu à sa propre vitesse quand la galerie traverse l'écran, et revient alignée quand
// la galerie est centrée. Désactivé en mode « réduction des animations » et en économie de données ; seules les galeries
// proches de l'écran sont recalculées ; amplitude réduite sur petit écran.
function initGalleryParallax() {
  const grids = Array.from(document.querySelectorAll('.portfolio-bento[data-parallax]'));
  if (!grids.length || !('IntersectionObserver' in window)) return;
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const saveData = Boolean(navigator.connection && navigator.connection.saveData);
  if (reduceMotion || saveData) return;

  // amplitude (px) atteinte par chaque vignette quand la galerie entre ou sort de l'écran ; 0 au centre
  const AMP = { web: [6, 18, 28], phones: [10, 28, 18, 34], stack: [3, 6, 6], flyers: [22, 12, 30] };
  const items = grids.map((el) => ({
    el,
    tiles: Array.from(el.querySelectorAll('.p-tile')),
    amps: AMP[el.dataset.parallax] || [14],
    near: false,
  }));

  let queued = false;
  const update = () => {
    queued = false;
    const vh = window.innerHeight;
    const scale = window.innerWidth < 640 ? 0.6 : 1;
    items.forEach((it) => {
      if (!it.near) return;
      const r = it.el.getBoundingClientRect();
      const range = vh / 2 + r.height / 2; // distance centre-écran → bord au moment où la galerie entre / sort
      const progress = Math.max(-1, Math.min(1, (r.top + r.height / 2 - vh / 2) / range)); // -1 … 0 … 1
      it.tiles.forEach((tile, i) => {
        const y = -progress * it.amps[i % it.amps.length] * scale;
        tile.style.setProperty('--py', `${y.toFixed(1)}px`);
      });
    });
  };
  const request = () => {
    if (!queued) {
      queued = true;
      window.requestAnimationFrame(update);
    }
  };

  const observer = new IntersectionObserver(
    (entries) => {
      entries.forEach((e) => {
        const it = items.find((x) => x.el === e.target);
        if (it) it.near = e.isIntersecting;
      });
      request();
    },
    { rootMargin: '200px 0px' }
  );
  items.forEach((it) => observer.observe(it.el));
  window.addEventListener('scroll', request, { passive: true });
  window.addEventListener('resize', request);
}

function initNotifications() {
  const navItem = document.getElementById('notif-nav-item');
  const list = document.getElementById('notif-list');
  const markAllBtn = document.getElementById('notif-mark-all');
  if (!navItem || !list) return;

  list.addEventListener('click', async (e) => {
    const item = e.target.closest('.notif-item');
    if (!item) return;
    const id = item.dataset.id;
    const link = item.dataset.link;
    if (item.classList.contains('is-unread')) {
      await notifAction('mark_read', { id });
    }
    if (link) window.location.href = link;
    else refreshNotifications();
  });

  markAllBtn?.addEventListener('click', async () => {
    await notifAction('mark_all', {});
    refreshNotifications();
  });

  refreshNotifications();
  // Rafraîchit le compteur périodiquement pour rester à jour sans recharger la page.
  setInterval(refreshNotifications, 60000);
}

function initTrainingPageReveal() {
  if (!document.body.classList.contains('training-detail-page')) return;
  document.body.classList.add('is-ready');
  const items = document.querySelectorAll('[data-reveal]');
  if (!('IntersectionObserver' in window)) {
    items.forEach((item) => item.classList.add('is-visible'));
    return;
  }
  const observer = new IntersectionObserver((entries, currentObserver) => {
    entries.forEach((entry) => {
      if (entry.isIntersecting) {
        entry.target.classList.add('is-visible');
        currentObserver.unobserve(entry.target);
      }
    });
  }, { threshold: 0.14, rootMargin: '0px 0px -40px 0px' });
  items.forEach((item) => observer.observe(item));
}

document.addEventListener('DOMContentLoaded', () => {
  mountLayout();
  initTrainingPageReveal();
  initI18n();
  refreshTranslations(); // applique la langue au header/footer qui viennent d'être injectés
  initNavDropdowns();
  initMobileMenu();
  try {
    applyMemberCtas(localStorage.getItem(MEMBER_FLAG) === '1');
  } catch (e) {
    /* pas de stockage : on part de l'état « visiteur » */
  }
  syncAccountMenu();
  mountBackToTop();
  prefillContactService();
  initServiceOffers();
  initPriceBands();
  initGalleryVideos();
  initGalleryParallax();
  mountContactForm();
  initPasswordToggles();
  initNotifications();

  const heroCanvas = document.getElementById('hero-bg');
  if (heroCanvas) mountHeroBackground(heroCanvas);
});
