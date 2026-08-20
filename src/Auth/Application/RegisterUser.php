<?php

declare(strict_types=1);

namespace App\Auth\Application;

use App\Auth\Domain\AuthException;
use App\Shared\Config\Env;
use PDO;
use PDOException;
use Throwable;

final class RegisterUser
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function execute(string $name, string $email, string $password, string $initialBalance): int
    {
        $name = trim($name);
        $email = mb_strtolower(trim($email));
        $balance = $this->validate($name, $email, $password, $initialBalance);

        $this->pdo->beginTransaction();

        try {
            $counter = $this->pdo->prepare(
                "SELECT counter_value FROM system_counters WHERE counter_key = 'registered_users' FOR UPDATE",
            );
            $counter->execute();

            if ((int) $counter->fetchColumn() >= Env::int('MAX_REGISTERED_USERS', 10)) {
                throw new AuthException('El límite de usuarios de demostración ha sido alcanzado.');
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO users (name, email, password_hash, initial_balance, cash_balance)
                 VALUES (:name, :email, :password_hash, :initial_balance, :cash_balance)',
            );
            $insert->execute([
                'name' => $name,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_BCRYPT),
                'initial_balance' => $balance,
                'cash_balance' => $balance,
            ]);

            $userId = (int) $this->pdo->lastInsertId();
            $session = $this->pdo->prepare(
                'INSERT INTO simulation_sessions (user_id, sequence_number, initial_balance)
                 VALUES (:user_id, 1, :initial_balance)',
            );
            $session->execute(['user_id' => $userId, 'initial_balance' => $balance]);

            $this->pdo->exec(
                "UPDATE system_counters SET counter_value = counter_value + 1
                 WHERE counter_key = 'registered_users'",
            );

            $this->pdo->commit();

            return $userId;
        } catch (PDOException $error) {
            $this->rollBack();

            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new AuthException('No se ha podido completar el registro con esos datos.');
            }

            throw $error;
        } catch (Throwable $error) {
            $this->rollBack();
            throw $error;
        }
    }

    private function validate(string $name, string $email, string $password, string $initialBalance): string
    {
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new AuthException('El nombre debe tener entre 2 y 100 caracteres.');
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            throw new AuthException('Introduce un correo electrónico válido.');
        }

        if (mb_strlen($password) < 10) {
            throw new AuthException('La contraseña debe tener al menos 10 caracteres.');
        }

        if (!is_numeric($initialBalance)) {
            throw new AuthException('El saldo inicial no es válido.');
        }

        $minimum = Env::string('MIN_INITIAL_BALANCE', '1000');
        $maximum = Env::string('MAX_INITIAL_BALANCE', '1000000');

        if (bccomp($initialBalance, $minimum, 8) < 0 || bccomp($initialBalance, $maximum, 8) > 0) {
            throw new AuthException(sprintf('El saldo inicial debe estar entre %s y %s USD.', $minimum, $maximum));
        }

        return bcadd($initialBalance, '0', 8);
    }

    private function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}

