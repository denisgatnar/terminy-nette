<?php
declare(strict_types=1);

namespace App\Model;

use Nette\Database\Explorer;
use Nette\Security\AuthenticationException;
use Nette\Security\Authenticator as IAuthenticator;
use Nette\Security\IIdentity;
use Nette\Security\Passwords;
use Nette\Security\SimpleIdentity;

final class Authenticator implements IAuthenticator
{
    public function __construct(
        private Explorer $db,
        private Passwords $passwords,
    ) {}

    public function authenticate(string $username, string $password): IIdentity
    {
        $username = trim($username);

        // 1. Zkusit najít pedagoga
        $pedagog = $this->db->query(
            'SELECT * FROM pedagogove WHERE kod_pedagoga = ?',
            $username,
        )->fetch();

        if ($pedagog !== null) {
            if (!$this->passwords->verify($password, $pedagog->heslo)) {
                throw new AuthenticationException('Nesprávné heslo.', self::InvalidCredential);
            }

            $fullName = trim(implode(' ', array_filter([
                $pedagog->tituly_pred_jmenem,
                $pedagog->jmeno,
                $pedagog->prijmeni,
                $pedagog->tituly_za_jmenem,
            ])));

            return new SimpleIdentity(
                $pedagog->kod_pedagoga,
                'pedagog',
                ['name' => $fullName],
            );
        }

        // 2. Zkusit najít studenta
        $student = $this->db->query(
            'SELECT * FROM studenti WHERE kod_studenta = ?',
            $username,
        )->fetch();

        if ($student !== null) {
            if (!$this->passwords->verify($password, $student->heslo)) {
                throw new AuthenticationException('Nesprávné heslo.', self::InvalidCredential);
            }

            return new SimpleIdentity(
                $student->kod_studenta,
                'student',
                ['name' => $student->jmeno . ' ' . $student->prijmeni],
            );
        }

        throw new AuthenticationException('Uživatel nebyl nalezen.', self::IdentityNotFound);
    }
}