<?php
// orders.php — espace membre : mes commandes de services + nouvelle commande
require_once __DIR__ . '/includes/orders.php';
require_once __DIR__ . '/includes/notifications.php';
require_once __DIR__ . '/includes/mailer.php';

$user = require_member($pdo);
$uid  = (int) $user['id'];
$ready = orders_ready($pdo);

$errors = [];
$form = [
    'service' => '',
    'title' => '',
    'brief' => '',
    'deadline' => '',
    'offre' => '',
    'formule' => '',
    'tarif' => '',
];

/* Pré-remplissage depuis "Recommander ce service" (order.php). */
if ($ready && $_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_GET['reorder'])) {
    $stmt = $pdo->prepare('SELECT category, service, title, brief FROM orders WHERE id = ? AND user_id = ?');
    $stmt->execute([(int) $_GET['reorder'], $uid]);
    if ($src = $stmt->fetch()) {
        $form['service'] = $src['category'] . '|' . $src['service'];
        $form['title']   = $src['title'];
        $form['brief']   = $src['brief'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        flash_set('error', 'Votre session a expiré. Réessayez.');
        redirect('/orders.php');
    }
    if (!$ready) {
        flash_set('error', 'Le suivi des commandes est momentanément indisponible.');
        redirect('/orders.php');
    }

    $form = [
        'service' => '',
        'title' => '',
        'brief' => '',
        'deadline' => '',
        'offre' => '',
        'formule' => '',
        'tarif' => '',
    ];

    foreach (array_keys($form) as $field) {
        if (isset($_POST[$field]) && !is_string($_POST[$field])) {
            $errors[] = 'Format des données invalide. Rechargez la page et réessayez.';
            break;
        }
        $form[$field] = trim($_POST[$field] ?? '');
    }

    $found = order_find_service($form['service']);
    if (!$found) {
        $errors[] = 'Choisissez un service dans la liste.';
    } else {
        $pricingError = order_validate_pricing_selection(
            $found[1],
            $form['offre'],
            $form['formule']
        );
        if ($pricingError !== null) $errors[] = $pricingError;
    }

    $tl = mb_strlen($form['title']);
    if ($tl < 3 || $tl > 150) $errors[] = 'Le titre doit contenir entre 3 et 150 caractères.';

    $bl = mb_strlen($form['brief']);
    if ($bl < 10 || $bl > 3000) $errors[] = 'La description doit contenir entre 10 et 3000 caractères.';

    $deadline = null;
    if ($form['deadline'] !== '') {
        $ok = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $form['deadline'], $m)
              && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
              && $form['deadline'] >= date('Y-m-d');
        if (!$ok) $errors[] = "L'échéance souhaitée doit être une date valide, aujourd'hui ou plus tard.";
        else $deadline = $form['deadline'];
    }

    if (empty($errors)) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND status IN ('pending','in_progress')");
        $stmt->execute([$uid]);
        if ((int) $stmt->fetchColumn() >= OPEN_ORDER_LIMIT) {
            $errors[] = 'Vous avez déjà ' . OPEN_ORDER_LIMIT . ' commandes ouvertes. Attendez leur avancement avant d\'en créer une nouvelle, ou contactez-nous.';
        }
    }

    if (empty($errors)) {
        [$category, $service] = $found;
        // Seuls les choix validés sont conservés ; le tarif du navigateur est ignoré.
        $header = price_header($form['offre'], $form['formule']);
        $bodyLimit = max(0, 3000 - mb_strlen($header, 'UTF-8'));
        $briefStored = $header . mb_substr($form['brief'], 0, $bodyLimit, 'UTF-8');
        $pdo->prepare(
            "INSERT INTO orders (user_id, category, service, title, brief, deadline, status)
             VALUES (?, ?, ?, ?, ?, ?, 'pending')"
        )->execute([$uid, $category, $service, $form['title'], $briefStored, $deadline]);
        $id = (int) $pdo->lastInsertId();
        $ref = order_ref($id);
        log_order_event($pdo, $id, 'pending');
        // Prévient l'équipe ; un échec d'envoi ne doit jamais empêcher l'enregistrement de la commande.
        notify_admin_new_order($user['full_name'], $user['email'], $id, $ref, $service, $form['title'], $briefStored, $deadline);
        // Accusé de réception au membre : email + notification interne (sa propre cloche).
        send_order_received_email($user['email'], $user['full_name'], $id, $ref, $form['title'], $service);
        notify_user($pdo, $uid, 'order_status', 'Commande ' . $ref . ' reçue',
            'Votre commande « ' . $form['title'] . ' » est enregistrée, en attente de prise en charge.', '/order.php?id=' . $id);
        flash_set('success', 'Commande ' . $ref . ' enregistrée. Nous revenons vers vous rapidement.');
        redirect('/order.php?id=' . $id);
    }
}

/* --- Liste + filtre + recherche --- */
$allOrders = [];
if ($ready) {
    $stmt = $pdo->prepare(
        'SELECT id, category, service, title, status, created_at
         FROM orders WHERE user_id = ? ORDER BY created_at DESC, id DESC'
    );
    $stmt->execute([$uid]);
    $allOrders = $stmt->fetchAll();
}

$counts = ['all' => count($allOrders), 'open' => 0, 'delivered' => 0, 'cancelled' => 0];
foreach ($allOrders as $o) {
    if (in_array($o['status'], ['pending', 'in_progress'], true)) $counts['open']++;
    elseif ($o['status'] === 'delivered') $counts['delivered']++;
    elseif ($o['status'] === 'cancelled') $counts['cancelled']++;
}

$filters = ['all' => 'Toutes', 'open' => 'En cours', 'delivered' => 'Livrées', 'cancelled' => 'Annulées'];
$filter = $_GET['status'] ?? 'all';
if (!isset($filters[$filter])) $filter = 'all';
$q = trim((string) ($_GET['q'] ?? ''));

$orders = array_values(array_filter($allOrders, function ($o) use ($filter, $q) {
    if ($filter === 'open' && !in_array($o['status'], ['pending', 'in_progress'], true)) return false;
    if ($filter === 'delivered' && $o['status'] !== 'delivered') return false;
    if ($filter === 'cancelled' && $o['status'] !== 'cancelled') return false;
    if ($q !== '') {
        if (preg_match('/^cmd-?0*(\d+)$/i', $q, $m)) return (int) $o['id'] === (int) $m[1];
        $needle = mb_strtolower($q);
        return str_contains(mb_strtolower($o['title']), $needle) || str_contains(mb_strtolower($o['service']), $needle);
    }
    return true;
}));

member_page_start('Mes commandes', 'Mes commandes', 'Passez une commande de service et suivez son avancement.', 'orders');

if (!$ready) {
    echo orders_unavailable_notice();
    member_page_end();
    exit;
}
?>

    <details class="order-new"<?= (!empty($errors) || isset($_GET['new']) || empty($allOrders)) ? ' open' : '' ?>>
      <summary class="btn-primary">+ Nouvelle commande</summary>

      <form class="form-box member-box" method="post" action="/orders.php"
            data-initial-offer="<?= e($form['offre']) ?>"
            data-initial-formula="<?= e($form['formule']) ?>"
            data-initial-tarif="<?= e($form['tarif']) ?>">
        <?php foreach ($errors as $err): ?>
          <div class="alert alert--error" role="alert"><?= e($err) ?></div>
        <?php endforeach; ?>
        <?= csrf_field() ?>

        <div class="form-row">
          <label for="service">Service</label>
          <select id="service" name="service" required>
            <option value="">— Choisir un service —</option>
            <?php foreach (order_catalog() as $catKey => $cat): ?>
              <optgroup label="<?= e($cat['label']) ?>">
                <?php foreach ($cat['services'] as $srv): $val = $catKey . '|' . $srv; ?>
                  <option value="<?= e($val) ?>"<?= $form['service'] === $val ? ' selected' : '' ?>><?= e($srv) ?></option>
                <?php endforeach; ?>
              </optgroup>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-row">
          <label for="title">Titre de la commande</label>
          <input type="text" id="title" name="title" required minlength="3" maxlength="150" placeholder="Ex : Logo et charte graphique pour mon restaurant" value="<?= e($form['title']) ?>">
        </div>
        <div class="form-row">
          <label for="brief">Décrivez votre besoin</label>
          <textarea id="brief" name="brief" required minlength="10" maxlength="3000" placeholder="Contexte, objectifs, public visé, références, formats souhaités…"><?= e($form['brief']) ?></textarea>
        </div>
        <div class="form-row">
          <label for="deadline">Échéance souhaitée <span class="form-hint-inline">(facultatif)</span></label>
          <input type="date" id="deadline" name="deadline" min="<?= e(date('Y-m-d')) ?>" value="<?= e($form['deadline']) ?>">
        </div>
        <button type="submit" class="btn-primary">Envoyer la commande</button>
      </form>
    </details>

    <?php if (!empty($allOrders)): ?>
      <div class="filter-chips" role="navigation" aria-label="Filtrer les commandes">
        <?php foreach ($filters as $key => $label): ?>
          <a href="/orders.php?status=<?= e($key) ?><?= $q !== '' ? '&amp;q=' . e(urlencode($q)) : '' ?>" class="chip<?= $key === $filter ? ' is-active' : '' ?>"><?= e($label) ?> (<?= (int) $counts[$key] ?>)</a>
        <?php endforeach; ?>
      </div>

      <form class="admin-search" method="get" action="/orders.php">
        <input type="hidden" name="status" value="<?= e($filter) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Rechercher : titre, service, CMD-0001…" aria-label="Rechercher une commande">
        <button type="submit" class="btn-outline btn-small">Rechercher</button>
      </form>

      <?php if (empty($orders)): ?>
        <div class="empty-state"><p>Aucune commande ne correspond.</p></div>
      <?php else: ?>
        <div class="order-list">
          <?php foreach ($orders as $o): ?>
            <a class="order-row" href="/order.php?id=<?= (int) $o['id'] ?>">
              <span class="order-row__ref"><?= e(order_ref($o['id'])) ?></span>
              <span class="order-row__main">
                <span class="order-row__title"><?= e($o['title']) ?></span>
                <span class="order-row__meta"><?= e(order_category_label($o['category'])) ?> · <?= e($o['service']) ?> · <?= e(fr_date($o['created_at'])) ?></span>
              </span>
              <?= order_badge($o['status']) ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>

<?php member_page_end(); ?>
