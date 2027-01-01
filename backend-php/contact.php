<?php
// contact.php — reçoit le formulaire de contact.html en AJAX (fetch) et
// répond en JSON. N'affiche aucune page : la mise en forme du message
// de succès/erreur est gérée côté client par src/main.js.
//
// Membre connecté  → la demande devient une commande de suivi (table `orders`),
//                    comme si elle venait de orders.php. Le visiteur suit ensuite
//                    son avancement depuis /orders.php, comme n'importe quelle commande.
// Visiteur anonyme → comportement inchangé : simple email à l'équipe.

require_once __DIR__ . '/includes/orders.php';
require_once __DIR__ . '/includes/notifications.php';
require_once __DIR__ . '/includes/contact-messages.php';
require_once __DIR__ . '/includes/mailer.php';

header('Content-Type: application/json; charset=utf-8');

$allowedServices = [
    "Formations (vue d'ensemble)",
    'Formation Bureautique',
    'Formation Cybersécurité',
    'Formation Graphique & Design',
    'Formation Programmation Python',
    'Formation SEO International',
    "Design & infographie (vue d'ensemble)",
    'Design graphique',
    'Design web / UX-UI',
    'Design réseaux sociaux',
    'Motion design',
    'Illustration',
    'Design de packaging',
    "Design d'espace / intérieur",
    "Développement d'applications (vue d'ensemble)",
    'Applications web',
    'Applications mobiles',
    'Logiciels métier',
    "Cybersécurité (vue d'ensemble)",
    'Audit de sécurité',
    "Test d'intrusion",
    'Conseil et stratégie',
    'Formation et sensibilisation',
    'Sécurité réseau',
    'Réponse à incident',
    'Sécurité cloud',
    'Sécurité des applications',
    "Flyers & templates (vue d'ensemble)",
    'Modèle Événementiel',
    'Modèle Promotion',
    'Modèle Annonces',
    'Modèle Recrutement',
    'Modèle Associatif',
    'Modèle Restaurant / Menu',
    'Modèle Informatif / Éducatif',
    'Modèle Politique',
    'Modèle Invitation',
    'Modèle Coupon / Réduction',
    'Autre / plusieurs services',
];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'errors' => ["Méthode non autorisée."]]);
    exit;
}

// Protection CSRF : toute soumission doit provenir d'une session valide.
if (!csrf_valid()) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'errors' => ["Votre session a expiré ou le formulaire n'est plus valide. Rechargez la page et réessayez."]
    ]);
    exit;
}

// Vérification des types : seuls les champs texte sont acceptés.
$textFields = [
    'website', 'name', 'company', 'email', 'service', 'message',
    'offre', 'formule', 'tarif',
];
foreach ($textFields as $field) {
    if (isset($_POST[$field]) && !is_string($_POST[$field])) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'errors' => ["Format des données invalide."]
        ]);
        exit;
    }
}

// Champ piège anti-robot : une valeur renseignée entraîne un rejet silencieux.
$website = trim($_POST['website'] ?? '');
if ($website !== '') {
    echo json_encode(['success' => true]);
    exit;
}

$name    = trim($_POST['name'] ?? '');
$company = trim($_POST['company'] ?? '');
$email   = trim($_POST['email'] ?? '');
$service = trim($_POST['service'] ?? '');
$message = trim($_POST['message'] ?? '');
$offre   = trim($_POST['offre'] ?? '');
$formule = trim($_POST['formule'] ?? '');
// Le tarif reçu du navigateur est volontairement ignoré.

$errors = [];

if ($name === '') {
    $errors[] = "Le nom est requis.";
} elseif (mb_strlen($name, 'UTF-8') > 150) {
    $errors[] = "Le nom ne doit pas dépasser 150 caractères.";
}

if ($company !== '' && mb_strlen($company, 'UTF-8') > 150) {
    $errors[] = "L'entreprise ne doit pas dépasser 150 caractères.";
}

if ($email === '' || mb_strlen($email, 'UTF-8') > 254
    || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = "Adresse email invalide ou trop longue.";
}

if ($message === '') {
    $errors[] = "Le message est requis.";
} elseif (mb_strlen($message, 'UTF-8') > 5000) {
    $errors[] = "Le message ne doit pas dépasser 5000 caractères.";
}

if ($service !== '' && !in_array($service, $allowedServices, true)) {
    $errors[] = "Service concerné invalide.";
} else {
    $pricingError = order_validate_pricing_selection(
        $service,
        $offre,
        $formule,
        true
    );
    if ($pricingError !== null) $errors[] = $pricingError;
}

if (!empty($errors)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'errors' => $errors]);
    exit;
}

// Les choix tarifaires validés sont ajoutés une seule fois au contenu.
$messageWithHeader = price_header($offre, $formule) . $message;

$uid = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

/** Vérifie le délai anti-spam et ne l'enregistre qu'après les autres contrôles. */
$checkContactRateLimit = static function (): void {
    $last = (int) ($_SESSION['contact_last_submit'] ?? 0);
    if (time() - $last < 30) {
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'errors' => ["Veuillez patienter quelques secondes avant d'envoyer une nouvelle demande."]
        ]);
        exit;
    }
    $_SESSION['contact_last_submit'] = time();
};

$trainingServices = [
    'Formation Bureautique',
    'Formation Cybersécurité',
    'Formation Graphique & Design',
    'Formation Programmation Python',
    'Formation SEO International',
];

if ($uid !== null && orders_ready($pdo) && !in_array($service, $trainingServices, true)) {
    // Membre connecté : les demandes de prestations deviennent des commandes.
// Les demandes de renseignements sur les formations restent des contacts.
    $stmt = $pdo->prepare('SELECT id, full_name, email FROM users WHERE id = ?');
    $stmt->execute([$uid]);
    $user = $stmt->fetch();

    if (!$user) {
        http_response_code(401);
        echo json_encode(['success' => false, 'errors' => ["Votre session a expiré. Rechargez la page et réessayez."]]);
        exit;
    }

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM orders WHERE user_id = ? AND status IN ('pending','in_progress')"
    );
    $countStmt->execute([$uid]);
    if ((int) $countStmt->fetchColumn() >= OPEN_ORDER_LIMIT) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'errors' => ['Vous avez déjà ' . OPEN_ORDER_LIMIT . ' commandes ouvertes. Attendez leur avancement avant d’en créer une nouvelle, ou contactez-nous.']
        ]);
        exit;
    }

    $checkContactRateLimit();

    $match = order_match_label($service);
    [$category, $orderService] = $match ?? ['autre', $service !== '' ? $service : 'Autre / plusieurs services'];

    $title = $service !== '' ? mb_substr($service, 0, 150) : 'Nouvelle demande de contact';

    $briefPrefix = "Demande envoyée depuis le formulaire de contact du site.\n\n"
                 . ($company !== '' ? "Entreprise : {$company}\n\n" : '');
    $briefHeader = $messageWithHeader;
    $briefLimit = max(0, 3000 - mb_strlen($briefPrefix, 'UTF-8'));
    $brief = $briefPrefix . mb_substr($briefHeader, 0, $briefLimit, 'UTF-8');

    $pdo->prepare(
        "INSERT INTO orders (user_id, category, service, title, brief, status)
         VALUES (?, ?, ?, ?, ?, 'pending')"
    )->execute([$uid, $category, $orderService, $title, $brief]);
    $id = (int) $pdo->lastInsertId();
    $ref = order_ref($id);
    log_order_event($pdo, $id, 'pending');

    // Prévient l'équipe : email + notification interne (cloche) aux comptes admin.
    notify_admin_new_order($user['full_name'], $user['email'], $id, $ref, $orderService, $title, $brief, null);
    notify_admins(
        $pdo,
        'admin_order',
        'Nouvelle commande',
        $ref . ' — ' . $title . ' (' . $orderService . ') par ' . $user['full_name'],
        '/admin-order.php?id=' . $id
    );
    // Accusé de réception au membre : email + notification interne (sa propre cloche).
    send_order_received_email($user['email'], $user['full_name'], $id, $ref, $title, $orderService);
    notify_user($pdo, $uid, 'order_status', 'Commande ' . $ref . ' reçue',
        'Votre demande « ' . $title . ' » est enregistrée, en attente de prise en charge.', '/order.php?id=' . $id);

    echo json_encode([
        'success' => true,
        'message' => "Merci ! Votre demande a été enregistrée comme commande {$ref}. Vous pouvez suivre son avancement depuis « Mes commandes ».",
    ]);
    exit;
}

// Visiteur non connecté : le délai anti-spam est vérifié avant l'archivage.
$checkContactRateLimit();

// Le message est préfixé une seule fois, avec les choix validés uniquement.
$message = $messageWithHeader;

// Visiteur non connecté : email à l'équipe + archivage + notification admin.
$msgId = save_contact_message($pdo, $name, $email, $company, $service, $message);

notify_admins(
    $pdo,
    'contact_visitor',
    'Nouveau message de contact',
    $name . ' (' . $email . ')' . ($service !== '' ? ' — ' . $service : '') . " : \n" . mb_substr($message, 0, 300),
    $msgId !== null ? '/admin-contact-messages.php#msg-' . $msgId : '/admin-contact-messages.php'
);

$sent = send_contact_email($name, $email, $company, $service, $message);

if (!$sent) {
    http_response_code(500);
    echo json_encode(['success' => false, 'errors' => ["L'envoi a échoué. Réessayez dans un instant ou écrivez-nous directement par email."]]);
    exit;
}

echo json_encode(['success' => true]);
