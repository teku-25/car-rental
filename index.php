<?php
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

$page = (string) ($_GET['page'] ?? 'home');
$error = '';
$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function formString(string $name, int $max = 500): string
{
    return mb_substr(trim((string) ($_POST[$name] ?? '')), 0, $max);
}

function one(array $rows): array
{
    return $rows[0] ?? [];
}

function carImage(array $car): string
{
    if (!empty($car['image_url'])) {
        return (string) $car['image_url'];
    }
    $photos = [
        'https://images.unsplash.com/photo-1492144534655-ae79c964c9d7?auto=format&fit=crop&w=1200&q=85',
        'https://images.unsplash.com/photo-1503376780353-7e6692767b70?auto=format&fit=crop&w=1200&q=85',
        'https://images.unsplash.com/photo-1552519507-da3b142c6e3d?auto=format&fit=crop&w=1200&q=85',
        'https://images.unsplash.com/photo-1549317661-bd32c8ce0db2?auto=format&fit=crop&w=1200&q=85',
        'https://images.unsplash.com/photo-1533473359331-0135ef1b58bf?auto=format&fit=crop&w=1200&q=85',
        'https://images.unsplash.com/photo-1494976388531-d1058494cdd8?auto=format&fit=crop&w=1200&q=85',
    ];
    $index = max(0, ((int) ($car['id'] ?? 1) - 1) % count($photos));
    return $photos[$index];
}

function daysBetween(string $start, string $end): int
{
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', $start);
    $b = DateTimeImmutable::createFromFormat('!Y-m-d', $end);
    if (!$a || !$b || $a->format('Y-m-d') !== $start || $b->format('Y-m-d') !== $end || $b <= $a) {
        return 0;
    }
    return (int) $a->diff($b)->days;
}

try {
    bootstrapAdmin();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verifyCsrf();
        $action = formString('action', 40);

        if ($action === 'login') {
            $email = strtolower(formString('email', 190));
            $rows = dbList('users', ['email' => 'eq.' . $email, 'limit' => '1']);
            $user = one($rows);
            if (!$user || empty($user['is_active']) || !password_verify((string) ($_POST['password'] ?? ''), (string) $user['password_hash'])) {
                throw new RuntimeException('Email or password is incorrect.');
            }
            if (!in_array($user['role'], ['admin','employee'], true)) {
                throw new RuntimeException('Staff sign-in only. Customers can book without an account.');
            }
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => (int) $user['id'], 'name' => $user['full_name'], 'email' => $user['email'], 'role' => $user['role']];
            flash('Welcome, ' . $user['full_name'] . '.');
            redirect('?page=admin');
        }

        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            flash('You have signed out.');
            redirect('./');
        }

        if ($action === 'book') {
            if (currentUser() && in_array(currentUser()['role'], ['admin','employee'], true)) {
                throw new RuntimeException('Staff accounts cannot make customer bookings. Sign out to continue as a guest.');
            }
            $carId = filter_var($_POST['car_id'] ?? null, FILTER_VALIDATE_INT);
            $pickup = formString('pickup_date', 10);
            $return = formString('return_date', 10);
            $guestName = formString('guest_name', 120);
            $guestEmail = strtolower(formString('guest_email', 190));
            $guestPhone = formString('guest_phone', 40);
            $days = daysBetween($pickup, $return);
            if (!$carId || $days < 1 || $pickup < date('Y-m-d') || $guestName === '' || !filter_var($guestEmail, FILTER_VALIDATE_EMAIL) || $guestPhone === '') {
                throw new RuntimeException('Enter your name, valid email, phone, car, and valid pickup and return dates.');
            }
            $car = one(dbList('cars', ['id' => 'eq.' . $carId, 'status' => 'eq.available', 'limit' => '1']));
            if (!$car) {
                throw new RuntimeException('That car is not available for booking.');
            }
            $overlap = dbList('bookings', [
                'car_id' => 'eq.' . $carId,
                'status' => 'in.(pending,approved)',
                'pickup_date' => 'lt.' . $return,
                'return_date' => 'gt.' . $pickup,
                'limit' => '1',
            ]);
            if ($overlap) {
                throw new RuntimeException('Those dates overlap another request. Please choose different dates.');
            }
            $rate = (float) $car['price_per_day'];
            dbInsert('bookings', [
                'user_id' => currentUser()['id'] ?? null,
                'guest_name' => $guestName,
                'guest_email' => $guestEmail,
                'guest_phone' => $guestPhone,
                'car_id' => $carId,
                'pickup_date' => $pickup, 'return_date' => $return,
                'total_days' => $days, 'daily_rate' => $rate,
                'total_price' => round($days * $rate, 2),
            ]);
            flash('Booking request sent. The rental team will contact you at ' . $guestEmail . ' to confirm it.');
            redirect('./');
        }

        if ($action === 'save-car') {
            requireRole(['admin']);
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $brand = formString('brand', 80);
            $model = formString('model', 100);
            $year = filter_var($_POST['model_year'] ?? null, FILTER_VALIDATE_INT);
            $registration = strtoupper(formString('registration_number', 30));
            $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $seats = filter_var($_POST['seats'] ?? 5, FILTER_VALIDATE_INT);
            $price = filter_var($_POST['price_per_day'] ?? null, FILTER_VALIDATE_FLOAT);
            $transmission = formString('transmission', 20);
            $image = formString('image_url', 600);
            $description = formString('description', 1000);
            if (!$brand || !$model || !$year || !$registration || !$seats || $price === false || $price < 0 || !in_array($transmission, ['Automatic','Manual'], true)) {
                throw new RuntimeException('Complete the required car fields with valid values.');
            }
            if (!empty($_FILES['image_file']['name'])) {
                if ($_FILES['image_file']['error'] !== UPLOAD_ERR_OK || $_FILES['image_file']['size'] > 5 * 1024 * 1024) {
                    throw new RuntimeException('Car image must upload successfully and be 5 MB or smaller.');
                }
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES['image_file']['tmp_name']);
                $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                if (!isset($extensions[$mime]) || !getimagesize($_FILES['image_file']['tmp_name'])) {
                    throw new RuntimeException('Upload a valid JPG, PNG, or WEBP image.');
                }
                $filename = bin2hex(random_bytes(18)) . '.' . $extensions[$mime];
                if (!move_uploaded_file($_FILES['image_file']['tmp_name'], __DIR__ . '/uploads/' . $filename)) {
                    throw new RuntimeException('Could not save the image. Check that the uploads folder is writable.');
                }
                $image = 'uploads/' . $filename;
            }
            $carData = ['brand' => $brand, 'model' => $model, 'model_year' => $year, 'registration_number' => $registration, 'category_id' => $categoryId, 'seats' => $seats, 'transmission' => $transmission, 'price_per_day' => round((float) $price, 2), 'image_url' => $image, 'description' => $description];
            if ($id) {
                dbUpdate('cars', ['id' => 'eq.' . $id], $carData);
            } else {
                dbInsert('cars', $carData);
            }
            flash($id ? 'Car updated.' : 'Car added.');
            redirect('?page=manage-cars');
        }

        if ($action === 'car-status') {
            requireRole(['admin']);
            $id = filter_var($_POST['car_id'] ?? null, FILTER_VALIDATE_INT);
            $status = formString('status', 20);
            if (!$id || !in_array($status, ['available','maintenance','inactive'], true)) {
                throw new RuntimeException('Invalid car status.');
            }
            dbUpdate('cars', ['id' => 'eq.' . $id], ['status' => $status]);
            flash('Car status updated.');
            redirect('?page=manage-cars');
        }

        if ($action === 'delete-car') {
            requireRole(['admin']);
            $id = filter_var($_POST['car_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || dbList('bookings', ['car_id' => 'eq.' . $id, 'limit' => '1'])) {
                throw new RuntimeException('This car has booking history, so it cannot be deleted. Disable it instead.');
            }
            dbDelete('cars', ['id' => 'eq.' . $id]);
            flash('Car deleted.');
            redirect('?page=manage-cars');
        }

        if ($action === 'create-category') {
            requireRole(['admin']);
            $name = formString('name', 80);
            if ($name === '') {
                throw new RuntimeException('Enter a category name.');
            }
            dbInsert('categories', ['name' => $name, 'description' => formString('description', 300)]);
            flash('Car category added.');
            redirect('?page=manage-cars');
        }

        if ($action === 'contact-send') {
            $name = formString('full_name', 120);
            $email = strtolower(formString('email', 190));
            $message = formString('message', 2000);
            if (formString('website', 200) !== '') {
                flash('Thank you. Your message was received.');
                redirect('?page=contact');
            }
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($message) < 10) {
                throw new RuntimeException('Please enter your name, valid email, and a message of at least 10 characters.');
            }
            dbInsert('support_requests', ['user_id' => currentUser()['id'] ?? null, 'full_name' => $name, 'email' => $email, 'message' => $message]);
            flash('Thank you. Your support message was sent.');
            redirect('?page=contact');
        }

        if ($action === 'resolve-support') {
            requireRole(['admin','employee']);
            $id = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                throw new RuntimeException('Invalid support request.');
            }
            dbUpdate('support_requests', ['id' => 'eq.' . $id], ['status' => 'resolved']);
            flash('Support request marked resolved.');
            redirect('?page=support');
        }

        if ($action === 'booking-decision') {
            requireRole(['admin','employee']);
            $id = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT);
            $status = formString('status', 20);
            if (!$id || !in_array($status, ['approved','rejected','completed'], true)) {
                throw new RuntimeException('Invalid booking decision.');
            }
            dbUpdate('bookings', ['id' => 'eq.' . $id, 'status' => 'eq.pending'], ['status' => $status, 'admin_note' => formString('admin_note', 500)]);
            flash('Booking updated.');
            redirect('?page=bookings');
        }

        if ($action === 'record-payment') {
            requireRole(['admin','employee']);
            $bookingId = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT);
            $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
            $method = formString('method', 30);
            if (!$bookingId || $amount === false || $amount <= 0 || !in_array($method, ['cash','bank_transfer','card','other'], true)) {
                throw new RuntimeException('Enter a valid booking, payment amount, and method.');
            }
            $booking = one(dbList('bookings', ['id' => 'eq.' . $bookingId, 'select' => 'id,status,total_price', 'limit' => '1']));
            if (!$booking || !in_array($booking['status'], ['approved','completed'], true)) {
                throw new RuntimeException('Payments can only be recorded for approved or completed bookings.');
            }
            $paidRows = dbList('payments', ['booking_id' => 'eq.' . $bookingId, 'status' => 'eq.paid', 'select' => 'amount']);
            $paidSoFar = array_sum(array_map(fn($row) => (float)$row['amount'], $paidRows));
            if ($paidSoFar + (float)$amount > (float)$booking['total_price']) {
                throw new RuntimeException('Payment exceeds the amount still due for this booking.');
            }
            dbInsert('payments', ['booking_id' => $bookingId, 'amount' => round((float) $amount, 2), 'method' => $method, 'status' => 'paid', 'reference' => formString('reference', 100), 'received_at' => date(DATE_ATOM)]);
            flash('Payment recorded.');
            redirect('?page=payments');
        }

        if ($action === 'create-employee') {
            requireRole(['admin']);
            $name = formString('full_name', 120);
            $email = strtolower(formString('email', 190));
            $phone = formString('phone', 40);
            $title = formString('job_title', 100);
            $salary = filter_var($_POST['salary'] ?? 0, FILTER_VALIDATE_FLOAT);
            $password = (string) ($_POST['password'] ?? '');
            if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$title || $salary === false || $salary < 0 || strlen($password) < 10) {
                throw new RuntimeException('Enter valid employee details and a password with at least 10 characters.');
            }
            $user = one(dbInsert('users', ['full_name' => $name, 'email' => $email, 'phone' => $phone, 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'role' => 'employee']));
            dbInsert('employees', ['user_id' => (int) $user['id'], 'job_title' => $title, 'salary' => round((float) $salary, 2)]);
            flash('Employee account created.');
            redirect('?page=employees');
        }

        if ($action === 'toggle-user') {
            requireRole(['admin']);
            $id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || $id === currentUser()['id']) {
                throw new RuntimeException('You cannot disable your own account here.');
            }
            $u = one(dbList('users', ['id' => 'eq.' . $id, 'select' => 'is_active,role', 'limit' => '1']));
            if (!$u || $u['role'] === 'admin') {
                throw new RuntimeException('That account cannot be changed.');
            }
            dbUpdate('users', ['id' => 'eq.' . $id], ['is_active' => !$u['is_active']]);
            flash('User account updated.');
            redirect('?page=customers');
        }

        throw new RuntimeException('Unknown request.');
    }

    $user = currentUser();
    $cars = [];
    $categories = [];
    if (in_array($page, ['home','cars','car'], true)) {
        $query = ['status' => 'eq.available', 'order' => 'created_at.desc', 'limit' => '100'];
        $term = trim((string) ($_GET['q'] ?? ''));
        if ($term !== '') {
            $term = preg_replace('/[^a-zA-Z0-9 -]/', '', $term) ?? '';
            $query['or'] = '(brand.ilike.*' . $term . '*,model.ilike.*' . $term . '*)';
        }
        $minPrice = filter_var($_GET['min_price'] ?? null, FILTER_VALIDATE_FLOAT);
        $maxPrice = filter_var($_GET['max_price'] ?? null, FILTER_VALIDATE_FLOAT);
        $priceFilters = [];
        if ($minPrice !== false && $minPrice !== null && $minPrice >= 0) $priceFilters[] = 'price_per_day.gte.' . $minPrice;
        if ($maxPrice !== false && $maxPrice !== null && $maxPrice >= 0) $priceFilters[] = 'price_per_day.lte.' . $maxPrice;
        if ($priceFilters) $query['and'] = '(' . implode(',', $priceFilters) . ')';
        $cars = dbList('cars', ['select' => '*,categories:rental_categories(name)'] + $query);
        $categories = dbList('categories', ['order' => 'name.asc']);
    }
    if (in_array($page, ['admin','manage-cars','bookings','customers','payments','employees','reports','support'], true)) {
        requireRole($page === 'admin' || $page === 'manage-cars' || $page === 'customers' || $page === 'employees' ? ['admin'] : ['admin','employee']);
    }
    if ($page === 'car') {
        $car = one(dbList('cars', ['id' => 'eq.' . (int) ($_GET['id'] ?? 0), 'status' => 'eq.available', 'select' => '*,categories:rental_categories(name)', 'limit' => '1']));
    }
    if ($page === 'manage-cars') {
        $cars = dbList('cars', ['select' => '*,categories:rental_categories(name)', 'order' => 'created_at.desc', 'limit' => '200']);
        $categories = dbList('categories', ['order' => 'name.asc']);
        $editCar = isset($_GET['edit']) ? one(dbList('cars', ['id' => 'eq.' . (int) $_GET['edit'], 'limit' => '1'])) : [];
    }
    if ($page === 'bookings' || $page === 'reports') {
        $bookings = dbList('bookings', ['select' => '*,users:rental_users(full_name,email,phone),cars:rental_cars(brand,model,registration_number)', 'order' => 'created_at.desc', 'limit' => '500']);
    }
    if ($page === 'customers') {
        $customers = dbList('users', ['select' => 'id,full_name,email,phone,role,is_active,created_at', 'order' => 'created_at.desc', 'limit' => '500']);
    }
    if ($page === 'payments') {
        $payments = dbList('payments', ['select' => '*,bookings:rental_bookings(id,user_id,cars:rental_cars(brand,model),users:rental_users(full_name))', 'order' => 'created_at.desc', 'limit' => '500']);
        $pendingBookings = dbList('bookings', ['status' => 'in.(approved,completed)', 'select' => 'id,total_price,users:rental_users(full_name),cars:rental_cars(brand,model)', 'order' => 'created_at.desc', 'limit' => '200']);
    }
    if ($page === 'employees') {
        $employees = dbList('employees', ['select' => '*,users:rental_users(full_name,email,phone,is_active)', 'order' => 'created_at.desc', 'limit' => '200']);
    }
    if ($page === 'support') {
        $supportRequests = dbList('support_requests', ['order' => 'created_at.desc', 'limit' => '500']);
    }
    if ($page === 'admin') {
        $allBookings = dbList('bookings', ['select' => 'id,status,total_price', 'limit' => '1000']);
        $allCars = dbList('cars', ['select' => 'id,status', 'limit' => '500']);
        $stats = [
            'Cars' => count($allCars), 'Booking requests' => count($allBookings),
            'Pending bookings' => count(array_filter($allBookings, fn($x) => $x['status'] === 'pending')),
            'Approved rentals' => count(array_filter($allBookings, fn($x) => $x['status'] === 'approved')),
        ];
    }
} catch (Throwable $ex) {
    $error = (getenv('APP_DEBUG') === 'true') ? $ex->getMessage() : 'Something went wrong. Check your Supabase settings and try again.';
}

$title = 'TEKU CAR RENTAL';
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/style.css?v=3" rel="stylesheet">
  <style>
    .car-card{border-radius:18px}.car-photo{height:245px;position:relative;background-color:#ddd}.car-photo:after{content:"";position:absolute;inset:auto 0 0;height:70px;background:linear-gradient(transparent,#0005);pointer-events:none}.car-photo .badge{position:relative;z-index:1;padding:.55rem .8rem}.car-card .p-4{padding:1.35rem!important}.car-card .btn-dark{border-radius:10px;padding:.7rem;font-weight:650}.car-detail-section{max-width:1240px}.detail-photo{min-height:480px;border-radius:22px;background-color:#e7e4dd}.car-detail-caption{display:flex;align-items:center;gap:12px;color:#73757b;font-size:.9rem}.car-detail-info h1{font-size:clamp(2rem,4vw,3.25rem);font-weight:800;letter-spacing:-.05em}.car-specs{display:grid;grid-template-columns:repeat(3,1fr);gap:9px;margin-top:22px}.car-specs span{padding:13px 14px;border:1px solid #e9e5dc;background:#fff;border-radius:12px;font-weight:700}.car-specs small{display:block;margin-top:3px;color:var(--muted);font-size:.75rem;font-weight:500}.booking-panel{max-width:none;margin-top:18px;border:1px solid #e9e5dc;border-radius:18px;padding:24px;box-shadow:0 12px 34px #11100010!important}.booking-heading h2{font-size:1.4rem;font-weight:750}.booking-heading p:last-child{color:var(--muted);font-size:.92rem;margin-bottom:18px}.booking-panel .form-label{font-size:.9rem;font-weight:650}.booking-panel .form-control{margin-top:6px;min-height:46px;border-color:#dedbd3;border-radius:9px}.booking-panel .form-control:focus{border-color:var(--gold);box-shadow:0 0 0 .2rem #caa45e30}.booking-dates{display:grid;grid-template-columns:1fr 1fr;gap:12px}.booking-panel .btn-gold{border-radius:10px}.booking-panel .calculated-total{margin:6px 0 16px;border:1px solid #eee4cc;border-radius:11px}.search-form .form-control{width:auto;flex:1 1 150px;min-height:46px;border-radius:10px}.search-form input[name="q"]{flex-basis:260px}.search-form button{flex:0 0 auto;border-radius:10px;padding-inline:20px}
    @media(max-width:767px){.detail-photo{min-height:300px}.car-detail-info h1{font-size:2.3rem}.booking-panel{padding:19px}.booking-dates{grid-template-columns:1fr}.car-photo{height:220px}.search-form{width:100%}}
  </style>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark site-nav sticky-top"><div class="container">
  <a class="navbar-brand fw-bold" href="./">TEKU <span>CAR RENTAL</span></a>
  <button class="navbar-toggler" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-label="Toggle menu"><span class="navbar-toggler-icon"></span></button>
  <div class="collapse navbar-collapse" id="mainNav"><div class="navbar-nav ms-auto align-items-lg-center gap-lg-2">
    <a class="nav-link" href="?page=cars">Our cars</a>
    <?php if ($user && in_array($user['role'], ['admin','employee'], true)): ?><a class="nav-link" href="?page=admin">Dashboard</a><a class="nav-link" href="?page=bookings">Bookings</a><a class="nav-link" href="?page=payments">Payments</a><a class="nav-link" href="?page=support">Support</a><?php endif; ?>
    <?php if ($user && $user['role'] === 'admin'): ?><a class="nav-link" href="?page=manage-cars">Manage cars</a><?php endif; ?>
    <?php if ($user): ?><span class="nav-link text-gold">Hi, <?= e($user['name']) ?></span><form method="post" class="d-inline"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="logout"><button class="btn btn-outline-gold btn-sm">Sign out</button></form><?php else: ?><a class="btn btn-outline-gold btn-sm" href="?page=login">Staff sign in</a><?php endif; ?>
  </div></div>
</div></nav>

<main>
<?php if ($notice): ?><div class="container mt-3"><div class="alert alert-<?= e($notice['type']) ?> mb-0"><?= e($notice['message']) ?></div></div><?php endif; ?>
<?php if ($error): ?><div class="container mt-3"><div class="alert alert-danger"><?= e($error) ?></div></div><?php endif; ?>

<?php if ($page === 'home' || $page === 'cars'): ?>
  <?php if ($page === 'home'): ?><section class="hero"><div class="container"><p class="eyebrow">DRIVE YOUR WAY</p><h1>Every journey<br><span>starts here.</span></h1><p class="lead">Find the right car for work, family trips, and everything in between.</p><a href="?page=cars" class="btn btn-gold btn-lg mt-3">Explore cars <span aria-hidden="true">→</span></a></div></section><?php endif; ?>
  <section class="container py-5"><div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4"><div><p class="eyebrow text-dark">OUR FLEET</p><h2><?= $page === 'home' ? 'Ready for the road' : 'Find your car' ?></h2></div><form class="search-form" method="get"><input type="hidden" name="page" value="cars"><input class="form-control" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Brand or model"><input class="form-control" name="min_price" type="number" min="0" step="0.01" value="<?= e($_GET['min_price'] ?? '') ?>" placeholder="Min ETB"><input class="form-control" name="max_price" type="number" min="0" step="0.01" value="<?= e($_GET['max_price'] ?? '') ?>" placeholder="Max ETB"><button class="btn btn-dark">Search</button></form></div>
    <?php if (!$cars): ?><div class="empty-state">No available cars are listed yet. Please check again soon.<?php if ($user && $user['role'] === 'admin'): ?> <a href="?page=manage-cars">Add a car</a>.<?php endif; ?></div><?php else: ?><div class="row g-4"><?php foreach ($cars as $car): ?><div class="col-md-6 col-xl-4"><article class="car-card h-100"><div class="car-photo" style="background-image:url('<?= e(carImage($car)) ?>')"><span class="badge text-bg-dark"><?= e($car['categories']['name'] ?? 'Rental car') ?></span></div><div class="p-4"><div class="d-flex justify-content-between gap-3"><h3><?= e($car['brand'] . ' ' . $car['model']) ?></h3><span class="price">ETB <?= number_format((float)$car['price_per_day'], 2) ?><small>/day</small></span></div><p class="text-secondary mb-3"><?= e($car['model_year']) ?> · <?= e($car['seats']) ?> seats · <?= e($car['transmission']) ?></p><a class="btn btn-dark w-100" href="?page=car&id=<?= (int)$car['id'] ?>">View details</a></div></article></div><?php endforeach; ?></div><?php endif; ?>
  </section>
<?php elseif ($page === 'car'): ?>
  <section class="container py-5 car-detail-section"><?php if (empty($car)): ?><div class="empty-state">Car not found or no longer available.</div><?php else: ?><div class="row g-5 align-items-start"><div class="col-lg-7"><div class="detail-photo" style="background-image:url('<?= e(carImage($car)) ?>')"></div><div class="car-detail-caption mt-3"><span class="badge rounded-pill text-bg-dark"><?= e($car['categories']['name'] ?? 'TEKU FLEET') ?></span><span>Available to request</span></div></div><div class="col-lg-5 car-detail-info"><p class="eyebrow text-dark">CHOOSE YOUR RIDE</p><h1><?= e($car['brand'] . ' ' . $car['model']) ?></h1><p class="text-secondary"><?= e($car['description']) ?></p><div class="car-specs"><span><?= e($car['model_year']) ?><small>Year</small></span><span><?= e($car['seats']) ?><small>Seats</small></span><span><?= e($car['transmission']) ?><small>Transmission</small></span></div><p class="price display-6 mt-3">ETB <?= number_format((float)$car['price_per_day'],2) ?><small>/day</small></p>
  <?php if ($user && in_array($user['role'], ['admin','employee'], true)): ?><p class="alert alert-info">Staff accounts cannot make customer bookings. Sign out to continue as a guest.</p><?php else: ?><form method="post" class="booking-form booking-panel card card-body shadow-sm" data-rate="<?= e($car['price_per_day']) ?>"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="book"><input type="hidden" name="car_id" value="<?= (int)$car['id'] ?>"><div class="booking-heading"><p class="eyebrow text-dark mb-1">NO ACCOUNT NEEDED</p><h2>Request this car</h2><p>Enter your details and rental dates. We’ll contact you to confirm.</p></div><label class="form-label">Your full name<input class="form-control" name="guest_name" autocomplete="name" placeholder="Name" required></label><label class="form-label">Email address<input class="form-control" type="email" name="guest_email" autocomplete="email" placeholder="you@example.com" required></label><label class="form-label">Phone number<input class="form-control" type="tel" name="guest_phone" autocomplete="tel" placeholder="Your phone number" required></label><div class="booking-dates"><label class="form-label">Pickup date<input class="form-control" type="date" name="pickup_date" min="<?= e(date('Y-m-d')) ?>" required></label><label class="form-label">Return date<input class="form-control" type="date" name="return_date" min="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" required></label></div><div class="calculated-total">Estimated total: <strong id="totalPrice">ETB 0.00</strong></div><button class="btn btn-gold btn-lg">Send booking request</button></form><?php endif; ?></div></div><?php endif; ?></section>
<?php elseif ($page === 'login'): ?>
  <section class="container py-5"><div class="auth-card"><p class="eyebrow text-dark">STAFF ACCESS</p><h1>Staff sign in</h1><p class="text-secondary">Customers can request a booking without creating an account.</p><form method="post" class="mt-4"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="login"><label class="form-label">Email<input class="form-control" name="email" type="email" autocomplete="username" required></label><label class="form-label">Password<input class="form-control" name="password" type="password" autocomplete="current-password" required></label><button class="btn btn-gold w-100 mt-2">Sign in</button></form></div></section>
<?php elseif ($page === 'admin'): ?>
  <section class="container py-5"><p class="eyebrow text-dark">OPERATIONS</p><h1>Admin dashboard</h1><div class="row g-3 my-3"><?php foreach ($stats as $label => $value): ?><div class="col-6 col-xl-3"><div class="stat-card"><span><?= e($label) ?></span><strong><?= (int)$value ?></strong></div></div><?php endforeach; ?></div><div class="admin-links"><?php if($user['role']==='admin'): ?><a href="?page=manage-cars">Manage cars</a><a href="?page=customers">Customers & access</a><a href="?page=employees">Employees</a><?php endif; ?><a href="?page=bookings">Review bookings</a><a href="?page=payments">Payments</a><a href="?page=reports">Reports</a><a href="?page=support">Support inbox</a></div></section>
<?php elseif ($page === 'manage-cars'): ?>
  <section class="container py-5"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2"><div><p class="eyebrow text-dark">FLEET</p><h1>Manage cars</h1></div><a href="?page=admin" class="btn btn-outline-dark">Dashboard</a></div><div class="row g-4 mt-1"><div class="col-lg-5"><div class="card card-body shadow-sm mb-3"><h2>Add category</h2><form method="post" class="row g-2"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="create-category"><div class="col-sm-5"><input class="form-control" name="name" placeholder="Category name" required></div><div class="col-sm-5"><input class="form-control" name="description" placeholder="Short description"></div><div class="col-sm-2"><button class="btn btn-dark">Add</button></div></form><small class="text-secondary mt-2">Existing: <?= e(implode(', ', array_column($categories, 'name'))) ?></small></div><div class="card card-body shadow-sm"><h2><?= empty($editCar) ? 'Add car' : 'Edit car' ?></h2><form method="post" enctype="multipart/form-data"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="save-car"><input type="hidden" name="id" value="<?= (int)($editCar['id'] ?? 0) ?>">
    <?php foreach (['brand'=>'Brand','model'=>'Model','model_year'=>'Year','registration_number'=>'Registration number','seats'=>'Seats','price_per_day'=>'Price per day'] as $key=>$label): ?><label class="form-label"><?= e($label) ?><input class="form-control" name="<?= e($key) ?>" value="<?= e($editCar[$key] ?? '') ?>" <?= in_array($key,['model_year','seats'],true) ? 'type="number"' : ($key === 'price_per_day' ? 'type="number" step="0.01" min="0"' : '') ?> required></label><?php endforeach; ?><label class="form-label">Photo (JPG, PNG, WEBP; max 5 MB)<input class="form-control" type="file" name="image_file" accept="image/jpeg,image/png,image/webp"></label><label class="form-label">Or image URL<input class="form-control" name="image_url" value="<?= e($editCar['image_url'] ?? '') ?>"></label>
    <label class="form-label">Category<select name="category_id" class="form-select"><option value="">None</option><?php foreach($categories as $cat): ?><option value="<?= (int)$cat['id'] ?>" <?= (string)($editCar['category_id'] ?? '') === (string)$cat['id'] ? 'selected' : '' ?>><?= e($cat['name']) ?></option><?php endforeach; ?></select></label><label class="form-label">Transmission<select name="transmission" class="form-select"><option>Automatic</option><option <?= ($editCar['transmission'] ?? '') === 'Manual' ? 'selected' : '' ?>>Manual</option></select></label><label class="form-label">Description<textarea class="form-control" name="description"><?= e($editCar['description'] ?? '') ?></textarea></label><button class="btn btn-gold">Save car</button></form></div></div><div class="col-lg-7"><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Car</th><th>Rate</th><th>Status</th><th>Actions</th></tr></thead><tbody><?php foreach($cars as $c): ?><tr><td><?= e($c['brand'].' '.$c['model']) ?><small class="d-block text-secondary"><?= e($c['registration_number']) ?></small></td><td>ETB <?= number_format((float)$c['price_per_day'],2) ?></td><td><?= e($c['status']) ?></td><td><a class="btn btn-sm btn-outline-dark" href="?page=manage-cars&edit=<?= (int)$c['id'] ?>">Edit</a><form method="post" class="d-inline"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="car-status"><input type="hidden" name="car_id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="status" value="<?= $c['status'] === 'inactive' ? 'available' : 'inactive' ?>"><button class="btn btn-sm btn-outline-warning"><?= $c['status'] === 'inactive' ? 'Activate' : 'Disable' ?></button></form><form method="post" class="d-inline" onsubmit="return confirm(&quot;Delete this car?&quot;)"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="delete-car"><input type="hidden" name="car_id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm btn-outline-danger">Delete</button></form></td></tr><?php endforeach; ?></tbody></table></div></div></div></section>
<?php elseif ($page === 'bookings'): ?>
  <section class="container py-5"><p class="eyebrow text-dark">RESERVATIONS</p><h1>Manage bookings</h1><div class="table-responsive mt-4"><table class="table align-middle"><thead><tr><th>Customer</th><th>Car</th><th>Dates</th><th>Total</th><th>Status / action</th></tr></thead><tbody><?php foreach($bookings as $b): ?><tr><td><?= e($b['users']['full_name'] ?? $b['guest_name'] ?? 'Guest') ?><small class="d-block text-secondary"><?= e($b['users']['email'] ?? $b['guest_email'] ?? '') ?><br><?= e($b['guest_phone'] ?? $b['users']['phone'] ?? '') ?></small></td><td><?= e(($b['cars']['brand'] ?? '').' '.($b['cars']['model'] ?? '')) ?></td><td><?= e($b['pickup_date']) ?> – <?= e($b['return_date']) ?></td><td>ETB <?= number_format((float)$b['total_price'],2) ?></td><td><span class="badge status-<?= e($b['status']) ?>"><?= e($b['status']) ?></span><?php if($b['status']==='pending'): ?><form method="post" class="d-flex gap-1 mt-2"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="booking-decision"><input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>"><button name="status" value="approved" class="btn btn-sm btn-success">Approve</button><button name="status" value="rejected" class="btn btn-sm btn-outline-danger">Reject</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php elseif ($page === 'customers'): ?>
  <section class="container py-5"><p class="eyebrow text-dark">PEOPLE</p><h1>Customers & access</h1><div class="table-responsive mt-4"><table class="table"><thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Role</th><th>Access</th></tr></thead><tbody><?php foreach($customers as $c): ?><tr><td><?= e($c['full_name']) ?></td><td><?= e($c['email']) ?></td><td><?= e($c['phone']) ?></td><td><?= e($c['role']) ?></td><td><?php if($c['role'] !== 'admin'): ?><form method="post"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="toggle-user"><input type="hidden" name="user_id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm <?= $c['is_active'] ? 'btn-outline-danger' : 'btn-success' ?>"><?= $c['is_active'] ? 'Disable' : 'Enable' ?></button></form><?php else: ?>Admin<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php elseif ($page === 'employees'): ?>
  <section class="container py-5"><p class="eyebrow text-dark">TEAM</p><h1>Employees</h1><div class="row g-4 mt-2"><div class="col-lg-5"><div class="card card-body"><h2>Add employee</h2><form method="post"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="create-employee"><?php foreach(['full_name'=>'Name','email'=>'Email','phone'=>'Phone','job_title'=>'Job title','salary'=>'Salary'] as $k=>$label): ?><label class="form-label"><?= e($label) ?><input class="form-control" name="<?= e($k) ?>" <?= $k==='email'?'type="email"':($k==='salary'?'type="number" step="0.01" min="0"':'') ?> <?= $k==='phone'?'':'required' ?>></label><?php endforeach; ?><label class="form-label">Temporary password<input class="form-control" name="password" type="password" minlength="10" required></label><button class="btn btn-gold">Create employee</button></form></div></div><div class="col-lg-7"><table class="table"><thead><tr><th>Name</th><th>Title</th><th>Salary</th><th>Status</th></tr></thead><tbody><?php foreach($employees as $emp): ?><tr><td><?= e($emp['users']['full_name'] ?? '') ?><small class="d-block"><?= e($emp['users']['email'] ?? '') ?></small></td><td><?= e($emp['job_title']) ?></td><td>ETB <?= number_format((float)$emp['salary'],2) ?></td><td><?= !empty($emp['users']['is_active'])?'Active':'Disabled' ?></td></tr><?php endforeach; ?></tbody></table></div></div></section>
<?php elseif ($page === 'payments'): ?>
  <section class="container py-5"><p class="eyebrow text-dark">FINANCE</p><h1>Payments</h1><div class="card card-body my-4"><h2>Record payment</h2><form method="post" class="row g-3 align-items-end"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="record-payment"><div class="col-md-5"><label class="form-label">Booking<select class="form-select" name="booking_id" required><option value="">Select approved booking</option><?php foreach($pendingBookings as $b): ?><option value="<?= (int)$b['id'] ?>">#<?= (int)$b['id'] ?> · <?= e(($b['users']['full_name']??$b['guest_name']??'Guest').' — '.($b['cars']['brand']??'').' '.($b['cars']['model']??'')) ?></option><?php endforeach; ?></select></label></div><div class="col-md-2"><label class="form-label">Amount<input class="form-control" name="amount" type="number" min="0.01" step="0.01" required></label></div><div class="col-md-2"><label class="form-label">Method<select class="form-select" name="method"><option>cash</option><option>bank_transfer</option><option>card</option><option>other</option></select></label></div><div class="col-md-2"><label class="form-label">Reference<input class="form-control" name="reference"></label></div><div class="col-md-1"><button class="btn btn-gold">Save</button></div></form></div><div class="table-responsive"><table class="table"><thead><tr><th>Booking</th><th>Customer</th><th>Car</th><th>Amount</th><th>Method</th><th>Status</th></tr></thead><tbody><?php foreach($payments as $p): ?><tr><td>#<?= (int)$p['booking_id'] ?></td><td><?= e($p['bookings']['users']['full_name'] ?? $p['bookings']['guest_name'] ?? 'Guest') ?></td><td><?= e(($p['bookings']['cars']['brand'] ?? '').' '.($p['bookings']['cars']['model'] ?? '')) ?></td><td>ETB <?= number_format((float)$p['amount'],2) ?></td><td><?= e($p['method']) ?></td><td><?= e($p['status']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php elseif ($page === 'reports'): ?>
  <?php $revenue = array_sum(array_map(fn($b) => $b['status'] === 'completed' ? (float)$b['total_price'] : 0, $bookings)); ?><section class="container py-5"><p class="eyebrow text-dark">ANALYTICS</p><h1>Rental reports</h1><div class="row g-3 my-3"><div class="col-md-4"><div class="stat-card"><span>Bookings listed</span><strong><?= count($bookings) ?></strong></div></div><div class="col-md-4"><div class="stat-card"><span>Completed rental value</span><strong>ETB <?= number_format($revenue,2) ?></strong></div></div><div class="col-md-4"><div class="stat-card"><span>Pending review</span><strong><?= count(array_filter($bookings, fn($b) => $b['status'] === 'pending')) ?></strong></div></div></div><a class="btn btn-dark" href="?page=bookings">View bookings</a></section>
<?php elseif ($page === 'contact'): ?>
  <section class="container py-5"><div class="auth-card"><p class="eyebrow text-dark">WE ARE HERE TO HELP</p><h1>Contact TEKU</h1><p class="text-secondary">Send the rental team a message. We will follow up using the email address you provide.</p><form method="post" class="mt-4"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="contact-send"><div class="d-none" aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div><label class="form-label">Full name<input class="form-control" name="full_name" value="<?= e($user['name'] ?? '') ?>" required></label><label class="form-label">Email<input class="form-control" type="email" name="email" value="<?= e($user['email'] ?? '') ?>" required></label><label class="form-label">Message<textarea class="form-control" name="message" minlength="10" maxlength="2000" rows="5" required></textarea></label><button class="btn btn-gold">Send message</button></form></div></section>
<?php elseif ($page === 'support'): ?>
  <section class="container py-5"><p class="eyebrow text-dark">CUSTOMER SUPPORT</p><h1>Support inbox</h1><?php if (!$supportRequests): ?><div class="empty-state mt-4">No support messages yet.</div><?php else: ?><div class="row g-3 mt-2"><?php foreach($supportRequests as $request): ?><div class="col-12"><article class="card card-body"><div class="d-flex justify-content-between flex-wrap gap-2"><strong><?= e($request['full_name']) ?> · <?= e($request['email']) ?></strong><span class="badge <?= $request['status']==='open'?'text-bg-warning':'text-bg-success' ?>"><?= e(ucfirst($request['status'])) ?></span></div><p class="my-3"><?= nl2br(e($request['message'])) ?></p><small class="text-secondary"><?= e($request['created_at']) ?></small><?php if($request['status']==='open'): ?><form method="post" class="mt-2"><input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="resolve-support"><input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>"><button class="btn btn-sm btn-outline-success">Mark resolved</button></form><?php endif; ?></article></div><?php endforeach; ?></div><?php endif; ?></section>
<?php else: ?><section class="container py-5"><div class="empty-state"><h1>Page not found</h1><a href="./">Return home</a></div></section><?php endif; ?>
</main>
<footer class="site-footer"><div class="container d-flex flex-wrap justify-content-between gap-3"><div><strong>TEKU CAR RENTAL</strong><div class="small">Drive with confidence.</div></div><div><a href="?page=cars">Our cars</a> <span class="mx-2">·</span> <a href="?page=contact">Contact</a> <span class="mx-2">·</span> <a href="?page=login">Staff sign in</a></div></div></footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/app.js"></script>
</body></html>
