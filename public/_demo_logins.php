<?php
$host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '';
$isLocal = preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host)
    || php_sapi_name() === 'cli-server';
if (!$isLocal) {
    http_response_code(403);
    exit('Forbidden');
}

$password = 'YouthNexus@123';
$groups = [
    'Club' => [
        ['President', 'club.gampaha@youthnexus.com'],
        ['Secretary', 'secretary.gampaha@youthnexus.com'],
        ['Treasurer', 'treasurer.gampaha@youthnexus.com'],
        ['Member (Dilini)', 'member.gampaha@youthnexus.com'],
        ['Member (Ruwan)', 'ruwan.silva@example.com'],
        ['Member (Sanduni)', 'sanduni.w@example.com'],
        ['Member (Nimal)', 'nimal.p@example.com'],
    ],
    'Divisional' => [
        ['Coordinator', 'damikarajithuru@gmail.com'],
        ['Secretary', 'damikarajithuru2@gmail.com'],
        ['Treasurer', 'divtreas.gampaha@youthnexus.com'],
    ],
    'Zonal' => [
        ['Coordinator', 'coord.kandy@youthnexus.com'],
        ['Secretary', 'zonalsec.western@youthnexus.com'],
        ['Treasurer', 'treasurer.kandy@youthnexus.com'],
    ],
    'National' => [
        ['NYSC Admin', 'nysc.admin@youthnexus.com'],
    ],
    'Unassigned' => [
        ['Test User', 'test@example.com'],
        ['Ishara', 'ishara.jayasinghe.demo@example.com'],
        ['Tharindu', 'tharindu.bandara.demo@example.com'],
        ['Chamodi', 'chamodi.rajapaksha.demo@example.com'],
        ['Naveen', 'naveen.ekanayake.demo@example.com'],
        ['Sachini', 'sachini.weerasooriya.demo@example.com'],
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Demo Logins</title>
<style>
  body { font-family: Arial, sans-serif; margin: 24px; }
  h3 { margin: 20px 0 8px; font-size: 14px; }
  form { display: inline; }
  button { margin: 2px; padding: 6px 12px; font-size: 13px; cursor: pointer; }
</style>
</head>
<body>
<?php foreach ($groups as $tier => $accounts): ?>
<h3><?= htmlspecialchars($tier) ?></h3>
<?php foreach ($accounts as [$label, $email]): ?>
<form method="post" action="_local_login.php"><input type="hidden" name="email" value="<?= htmlspecialchars($email) ?>"><input type="hidden" name="password" value="<?= htmlspecialchars($password) ?>"><button type="submit"><?= htmlspecialchars($label) ?></button></form>
<?php endforeach; ?>
<?php endforeach; ?>
</body>
</html>
