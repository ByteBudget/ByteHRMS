<?php
// public/locations.php - Company Locations Management
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

if (!hasRole('admin')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Admin privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$error = '';
$success = '';

// Handle Form Submissions (Create / Update / Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action     = $_POST['action'] ?? 'create';
    $locationId = filter_input(INPUT_POST, 'location_id', FILTER_VALIDATE_INT);

    try {
        if ($action === 'delete' && $locationId) {
            $oldStmt = $pdo->prepare('
                SELECT location_id, location_name, address_line1, address_line2, city, state_province, postal_code, country, phone_number, is_active
                FROM locations
                WHERE location_id = :id
                LIMIT 1
            ');
            $oldStmt->execute(['id' => $locationId]);
            $oldLoc = $oldStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare('DELETE FROM locations WHERE location_id = :id');
            $stmt->execute(['id' => $locationId]);

            if ($oldLoc && $stmt->rowCount() > 0) {
                logAudit(
                    $pdo,
                    'location.deleted',
                    'location',
                    $locationId,
                    'Deleted location "' . $oldLoc['location_name'] . '" (#' . $locationId . ')',
                    $oldLoc,
                    null
                );
            }

            $success = 'Location deleted successfully.';
        } else {
            $locationName = trim($_POST['location_name'] ?? '');
            $address1     = trim($_POST['address_line1'] ?? '');
            $address2     = trim($_POST['address_line2'] ?? '');
            $city         = trim($_POST['city'] ?? '');
            $state        = trim($_POST['state_province'] ?? '');
            $postalCode   = trim($_POST['postal_code'] ?? '');
            $country      = trim($_POST['country'] ?? 'USA');
            $phoneNumber  = trim($_POST['phone_number'] ?? '');
            $isActive     = isset($_POST['is_active']) ? 1 : 0;

            if (empty($locationName) || empty($address1) || empty($city) || empty($state) || empty($postalCode)) {
                $error = 'Location Name, Address Line 1, City, State/Province, and Postal Code are required.';
            } elseif ($action === 'update' && $locationId) {
                $oldStmt = $pdo->prepare('
                    SELECT location_id, location_name, address_line1, address_line2, city, state_province, postal_code, country, phone_number, is_active
                    FROM locations
                    WHERE location_id = :id
                    LIMIT 1
                ');
                $oldStmt->execute(['id' => $locationId]);
                $oldLoc = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                $stmt = $pdo->prepare('
                    UPDATE locations
                    SET location_name = :name,
                        address_line1 = :addr1,
                        address_line2 = :addr2,
                        city = :city,
                        state_province = :state,
                        postal_code = :zip,
                        country = :country,
                        phone_number = :phone,
                        is_active = :active
                    WHERE location_id = :id
                ');
                $stmt->execute([
                    'name'    => $locationName,
                    'addr1'   => $address1,
                    'addr2'   => $address2 !== '' ? $address2 : null,
                    'city'    => $city,
                    'state'   => $state,
                    'zip'     => $postalCode,
                    'country' => $country !== '' ? $country : 'USA',
                    'phone'   => $phoneNumber !== '' ? $phoneNumber : null,
                    'active'  => $isActive,
                    'id'      => $locationId
                ]);

                logAudit(
                    $pdo,
                    'location.updated',
                    'location',
                    $locationId,
                    'Updated location "' . $locationName . '" (#' . $locationId . ')',
                    $oldLoc,
                    [
                        'location_id'    => $locationId,
                        'location_name'  => $locationName,
                        'address_line1'  => $address1,
                        'address_line2'  => $address2 !== '' ? $address2 : null,
                        'city'           => $city,
                        'state_province' => $state,
                        'postal_code'    => $postalCode,
                        'country'        => $country !== '' ? $country : 'USA',
                        'phone_number'   => $phoneNumber !== '' ? $phoneNumber : null,
                        'is_active'      => $isActive,
                    ]
                );

                $success = 'Location updated successfully.';
            } else {
                $stmt = $pdo->prepare('
                    INSERT INTO locations (location_name, address_line1, address_line2, city, state_province, postal_code, country, phone_number, is_active)
                    VALUES (:name, :addr1, :addr2, :city, :state, :zip, :country, :phone, :active)
                ');
                $stmt->execute([
                    'name'    => $locationName,
                    'addr1'   => $address1,
                    'addr2'   => $address2 !== '' ? $address2 : null,
                    'city'    => $city,
                    'state'   => $state,
                    'zip'     => $postalCode,
                    'country' => $country !== '' ? $country : 'USA',
                    'phone'   => $phoneNumber !== '' ? $phoneNumber : null,
                    'active'  => $isActive
                ]);
                $newLocationId = $pdo->lastInsertId();

                logAudit(
                    $pdo,
                    'location.created',
                    'location',
                    $newLocationId,
                    'Created location "' . $locationName . '" (#' . $newLocationId . ')',
                    null,
                    [
                        'location_id'    => (int)$newLocationId,
                        'location_name'  => $locationName,
                        'address_line1'  => $address1,
                        'address_line2'  => $address2 !== '' ? $address2 : null,
                        'city'           => $city,
                        'state_province' => $state,
                        'postal_code'    => $postalCode,
                        'country'        => $country !== '' ? $country : 'USA',
                        'phone_number'   => $phoneNumber !== '' ? $phoneNumber : null,
                        'is_active'      => $isActive,
                    ]
                );

                $success = 'Location created successfully.';
            }
        }
    } catch (PDOException $e) {
        $error = 'Database error: ' . $e->getMessage();
    }
}

// Fetch record for inline editing if edit_id is passed
$editLoc = null;
$editId  = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM locations WHERE location_id = :id LIMIT 1');
    $editStmt->execute(['id' => $editId]);
    $editLoc = $editStmt->fetch();
}

$locations = $pdo->query('SELECT * FROM locations ORDER BY location_name ASC')->fetchAll();

$pageTitle = 'Locations Management';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Locations Management</h2>
            <p class="page-subtitle">Configure corporate offices, branches, and work locations.</p>
        </div>
    </div>

    <div class="settings-layout">
        <?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>

        <main class="settings-content">
            <?php if ($error): ?>
                <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
            <?php endif; ?>

            <!-- Add / Edit Location Form Card -->
            <div class="card">
                <div class="card-head">
                    <h3><?= $editLoc ? 'Edit Location' : 'Add New Location' ?></h3>
                </div>

                <form method="POST" action="locations.php" class="settings-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $editLoc ? 'update' : 'create' ?>">
                    <?php if ($editLoc): ?>
                        <input type="hidden" name="location_id" value="<?= (int)$editLoc['location_id'] ?>">
                    <?php endif; ?>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="location_name" class="field-label">Location Name *</label>
                            <input type="text" id="location_name" name="location_name" required placeholder="e.g. Corporate Headquarters" value="<?= htmlspecialchars($editLoc['location_name'] ?? '') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="phone_number" class="field-label">Phone Number</label>
                            <input type="text" id="phone_number" name="phone_number" placeholder="e.g. +1 (555) 019-2834" value="<?= htmlspecialchars($editLoc['phone_number'] ?? '') ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="address_line1" class="field-label">Address Line 1 *</label>
                            <input type="text" id="address_line1" name="address_line1" required placeholder="e.g. 100 Enterprise Way" value="<?= htmlspecialchars($editLoc['address_line1'] ?? '') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="address_line2" class="field-label">Address Line 2</label>
                            <input type="text" id="address_line2" name="address_line2" placeholder="Suite, Floor, Building (Optional)" value="<?= htmlspecialchars($editLoc['address_line2'] ?? '') ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-four-col">
                        <div class="field-group">
                            <label for="city" class="field-label">City *</label>
                            <input type="text" id="city" name="city" required placeholder="e.g. Salt Lake City" value="<?= htmlspecialchars($editLoc['city'] ?? '') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="state_province" class="field-label">State / Province *</label>
                            <input type="text" id="state_province" name="state_province" required placeholder="e.g. UT" value="<?= htmlspecialchars($editLoc['state_province'] ?? '') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="postal_code" class="field-label">Postal / ZIP Code *</label>
                            <input type="text" id="postal_code" name="postal_code" required placeholder="e.g. 84101" value="<?= htmlspecialchars($editLoc['postal_code'] ?? '') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="country" class="field-label">Country *</label>
                            <input type="text" id="country" name="country" required value="<?= htmlspecialchars($editLoc['country'] ?? 'USA') ?>" class="field-control">
                        </div>
                    </div>

                    <label class="choice-card <?= ($editLoc['is_active'] ?? 1) ? 'is-selected' : '' ?>">
                        <input type="checkbox" name="is_active" value="1" <?= ($editLoc['is_active'] ?? 1) ? 'checked' : '' ?>>
                        <span class="choice-card-body">
                            <strong class="choice-card-title">Active Location</strong>
                            <span class="choice-card-desc">Enable this site for department assignments, employee profiles, and shift scheduling.</span>
                        </span>
                    </label>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn">
                            <?= $editLoc ? 'Update Location' : 'Save Location' ?>
                        </button>
                        <?php if ($editLoc): ?>
                            <a href="locations.php" class="btn btn--secondary">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- Existing Locations List Card -->
            <div class="card">
                <div class="card-head">
                    <h3>Existing Locations</h3>
                    <span class="record-count-pill"><?= count($locations) ?> <?= count($locations) === 1 ? 'Location' : 'Locations' ?></span>
                </div>

                <?php if (!empty($locations)): ?>
                    <div class="locations-grid">
                        <?php foreach ($locations as $loc):
                            $isActive = !empty($loc['is_active']);
                            $line1    = htmlspecialchars($loc['address_line1']);
                            $line2    = !empty($loc['address_line2']) ? htmlspecialchars($loc['address_line2']) : '';
                            $cityLine = htmlspecialchars($loc['city'] . ', ' . $loc['state_province'] . ' ' . $loc['postal_code']);
                            $country  = htmlspecialchars($loc['country'] ?? 'USA');
                            $phone    = !empty($loc['phone_number']) ? htmlspecialchars($loc['phone_number']) : 'No phone listed';
                        ?>
                            <article class="location-item-card">
                                <div class="location-item-top">
                                    <div class="location-item-heading">
                                        <span class="location-id-tag">#<?= (int)$loc['location_id'] ?></span>
                                        <h4 class="location-item-title"><?= htmlspecialchars($loc['location_name']) ?></h4>
                                    </div>
                                    <span class="status-badge <?= $isActive ? 'status-badge--success' : 'status-badge--danger' ?>">
                                        <?= $isActive ? 'Active' : 'Inactive' ?>
                                    </span>
                                </div>

                                <div class="location-item-details">
                                    <div class="location-detail-block">
                                        <span class="location-detail-label">Address</span>
                                        <div class="location-address-lines">
                                            <span><?= $line1 ?></span>
                                            <?php if ($line2 !== ''): ?>
                                                <span><?= $line2 ?></span>
                                            <?php endif; ?>
                                            <span><?= $cityLine ?></span>
                                            <span class="settings-subtext"><?= $country ?></span>
                                        </div>
                                    </div>

                                    <div class="location-detail-block">
                                        <span class="location-detail-label">Phone</span>
                                        <span class="location-phone-value"><?= $phone ?></span>
                                    </div>
                                </div>

                                <div class="location-item-actions">
                                    <a href="locations.php?edit_id=<?= (int)$loc['location_id'] ?>" class="btn btn--secondary btn--sm">Edit</a>
                                    <form method="POST" action="locations.php" onsubmit="return confirm('Are you sure you want to delete this location?');" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="location_id" value="<?= (int)$loc['location_id'] ?>">
                                        <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="empty-state">No locations configured yet.</p>
                <?php endif; ?>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
