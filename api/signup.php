<?php
require __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

$f = fn(string $k): string => trim((string)($_POST[$k] ?? ''));

// 1. Required fields
foreach (['first_name','last_name','birth_date','contact_number','email','password',
          'address','emergency_name','emergency_contact','id_type','id_number'] as $k) {
    if ($f($k) === '') out(['ok' => false, 'error' => 'Please fill in all required fields.'], 422);
}

// 2. Validation
$email = strtolower($f('email'));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(['ok' => false, 'error' => 'Enter a valid email address.'], 422);

$pw = (string)($_POST['password'] ?? '');
if (strlen($pw) < 8 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw))
    out(['ok' => false, 'error' => 'Password needs 8+ characters with letters and numbers.'], 422);
if ($pw !== (string)($_POST['confirm'] ?? ''))
    out(['ok' => false, 'error' => 'Passwords do not match.'], 422);

$dob = DateTime::createFromFormat('Y-m-d', $f('birth_date'));
if (!$dob || $dob->diff(new DateTime())->y < 18)
    out(['ok' => false, 'error' => 'You must be 18 or older.'], 422);

if (empty($_POST['terms'])) out(['ok' => false, 'error' => 'Please accept the terms.'], 422);

$gender = in_array($f('gender'), ['female','male','non_binary','other','prefer_not_to_say'], true)
    ? $f('gender') : 'prefer_not_to_say';

// 3. Email must be unique
$st = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$st->execute([$email]);
if ($st->fetch()) out(['ok' => false, 'error' => 'That email already has an account.'], 409);

// 4. Save an uploaded image safely (real image type, max 5 MB, random file name)
function save_image(string $field): string {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK)
        out(['ok' => false, 'error' => 'Please upload both photos.'], 422);
    $file = $_FILES[$field];
    if ($file['size'] > 5 * 1024 * 1024) out(['ok' => false, 'error' => 'Each photo must be under 5 MB.'], 422);

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) out(['ok' => false, 'error' => 'Photos must be JPG, PNG or WEBP.'], 422);

    $dir = __DIR__ . '/../private/ids/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . $name))
        out(['ok' => false, 'error' => 'Could not save the photo.'], 500);
    return 'private/ids/' . $name;
}
$idPhoto = save_image('id_photo');
$selfie  = save_image('selfie_photo');

// 5. Insert the user and their default notification settings
try {
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO users
        (first_name, middle_name, last_name, gender, birth_date, contact_number, email, password_hash,
         address, emergency_name, emergency_contact, id_type, id_number, id_photo_path, selfie_photo_path)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([
            $f('first_name'), $f('middle_name') ?: null, $f('last_name'), $gender, $f('birth_date'),
            $f('contact_number'), $email, password_hash($pw, PASSWORD_DEFAULT),
            $f('address'), $f('emergency_name'), $f('emergency_contact'),
            $f('id_type'), $f('id_number'), $idPhoto, $selfie,
        ]);
    $pdo->prepare('INSERT INTO notification_preferences (user_id) VALUES (?)')->execute([$pdo->lastInsertId()]);
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    out(['ok' => false, 'error' => 'We could not create your account.'], 500);
}

out(['ok' => true]);