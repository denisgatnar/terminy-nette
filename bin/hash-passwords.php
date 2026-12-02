<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$configurator = App\Bootstrap::boot();
$container = $configurator->createContainer();
/** @var Nette\Database\Explorer $db */
$db = $container->getByType(Nette\Database\Explorer::class);
/** @var Nette\Security\Passwords $passwords */
$passwords = $container->getByType(Nette\Security\Passwords::class);

foreach (['pedagogove' => 'kod_pedagoga', 'studenti' => 'kod_studenta'] as $table => $pk) {
    $rows = $db->query("SELECT $pk, heslo FROM $table")->fetchAll();
    foreach ($rows as $row) {
        if (!str_starts_with($row->heslo, '$2y$') && !str_starts_with($row->heslo, '$argon2')) {
            $hash = $passwords->hash($row->heslo);
            $db->query("UPDATE $table SET heslo = ? WHERE $pk = ?", $hash, $row->$pk);
        }
    }
}

echo "Hesla pedagogů i studentů byla úspěšně zahashována.\n";