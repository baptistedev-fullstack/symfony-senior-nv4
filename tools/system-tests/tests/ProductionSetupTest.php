<?php

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Ce que la production exige, sans pile : le contrôle des secrets, compose.prod.yaml et infra/creer-secrets.sh.
 * tests/verifier-images.sh essaie ensuite les vraies images.
 *
 * Les fichiers du dépôt sont montés à la racine du conteneur : voir « system-tests » dans compose.yaml.
 */
final class ProductionSetupTest extends TestCase
{
    /** Les applications, et la forme courte de leur nom dans les variables. */
    private const APPS = ['ORDERS', 'STOCK', 'PAYMENT', 'NOTIFICATION', 'BANK'];

    /** @return list<string> */
    private static function secrets(): array
    {
        $secrets = ['POSTGRES_PASSWORD', 'BANK_API_TOKEN', 'BANK_WEBHOOK_SECRET'];
        foreach (self::APPS as $app) {
            $secrets[] = $app.'_APP_SECRET';
            if ('BANK' !== $app) {
                $secrets[] = $app.'_DB_PASSWORD';
                $secrets[] = $app.'_AMQP_PASSWORD';
            }
        }

        return $secrets;
    }

    /** @return iterable<string, array{string}> */
    public static function eachSecret(): iterable
    {
        foreach (self::secrets() as $name) {
            yield $name => [$name];
        }
    }

    /** @return array<string, string> des valeurs que le contrôle doit accepter */
    private static function goodValues(): array
    {
        $values = [];
        foreach (self::secrets() as $name) {
            $values[$name] = str_repeat('a1', 24);
        }
        $values['BANK_WEBHOOK_SECRET'] = 'whsec_'.base64_encode(str_repeat('s', 32));

        return $values;
    }

    /** @param array<string, string|false> $values false : la variable est absente */
    private static function check(array $values): Process
    {
        $process = new Process(['php', '/docker/verifier-environnement.php', 'secrets'], env: $values);
        $process->run();

        return $process;
    }

    public function testRandomValuesAreAccepted(): void
    {
        $process = self::check(self::goodValues());

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    #[DataProvider('eachSecret')]
    public function testAMissingOrEmptySecretIsRefused(string $name): void
    {
        foreach ([false, ''] as $value) {
            $process = self::check([$name => $value] + self::goodValues());

            self::assertSame(1, $process->getExitCode());
            self::assertStringContainsString("$name : est absente ou vide.", $process->getErrorOutput());
        }
    }

    /**
     * Toutes les valeurs de développement écrites dans le dépôt : compose.yaml, les fichiers .env et les réglages des tests.
     *
     * @return list<string>
     */
    private static function valuesOfTheRepository(): array
    {
        preg_match_all('/(?:PASSWORD|TOKEN|SECRET)\}?: "\$\{\w+:-([^}]+)\}"/', (string) file_get_contents('/compose.yaml'), $found);
        $values = $found[1];
        foreach ([...glob('/services/*') ?: [], '/fake-bank'] as $app) {
            foreach (['.env.dev', '.env.test'] as $file) {
                preg_match('/^APP_SECRET=\'?([^\'\n]+)/m', (string) file_get_contents("$app/$file"), $line);
                $values[] = $line[1] ?? self::fail("Pas d'APP_SECRET dans $app/$file.");
            }
            preg_match_all('/name="BANK_(?:API_TOKEN|WEBHOOK_SECRET)" value="([^"]+)"/', (string) file_get_contents("$app/phpunit.dist.xml"), $settings);
            $values = [...$values, ...$settings[1]];
        }

        return array_values(array_unique($values));
    }

    #[DataProvider('eachSecret')]
    public function testNoValueOfTheRepositoryIsAccepted(string $name): void
    {
        $values = self::valuesOfTheRepository();
        // Sans ce compte, un motif qui ne trouverait plus rien ferait réussir ce test.
        self::assertGreaterThanOrEqual(18, \count($values));

        foreach ($values as $value) {
            $process = self::check([$name => $value] + self::goodValues());

            self::assertSame(1, $process->getExitCode(), "$name accepte une valeur du dépôt.");
            self::assertStringContainsString("$name : vaut une valeur écrite dans le dépôt", $process->getErrorOutput());
            self::assertStringNotContainsString($value, $process->getErrorOutput().$process->getOutput(), 'La valeur est montrée.');
        }
    }

    public function testAShortAppSecretAndAPasswordThatBreaksAnAddressAreRefused(): void
    {
        $process = self::check(['ORDERS_APP_SECRET' => 'court', 'STOCK_DB_PASSWORD' => 'mot@de/passe'] + self::goodValues());

        self::assertStringContainsString('ORDERS_APP_SECRET : fait moins de 32 octets.', $process->getErrorOutput());
        self::assertStringContainsString('STOCK_DB_PASSWORD : contient un caractère', $process->getErrorOutput());
        self::assertStringNotContainsString('mot@de', $process->getErrorOutput());
    }

    /** @return array<string, array<string, mixed>> */
    private static function services(): array
    {
        $compose = Yaml::parseFile('/compose.prod.yaml', Yaml::PARSE_CUSTOM_TAGS);

        return $compose['services'];
    }

    public function testComposeGivesEverySecretWithoutADefaultValue(): void
    {
        $text = (string) file_get_contents('/compose.prod.yaml');

        foreach (self::secrets() as $name) {
            self::assertStringContainsString('${'.$name.':?', $text, "$name n'est pas obligatoire.");
            self::assertDoesNotMatchRegularExpression('/\$\{'.$name.'(?!:\?)[^\w]/', $text, "$name a aussi une autre forme.");
        }
        self::assertSame(self::secrets(), self::secretsOfTheCheck(), 'Le contrôle préalable ne reçoit pas chaque secret.');
        self::assertStringNotContainsString('ESSAIS', $text);
    }

    /** @return list<string> dans l'ordre de secrets() */
    private static function secretsOfTheCheck(): array
    {
        $given = array_keys(self::services()['secrets']['environment']);

        return array_values(array_intersect(self::secrets(), $given));
    }

    public function testOurContainersAreLockedDown(): void
    {
        $ours = array_filter(self::services(), static fn (array $service): bool => str_contains((string) ($service['image'] ?? ''), 'IMAGE_PREFIX'));

        // Un contrôle des secrets ; pour chaque service, sa préparation et ses processus ; la banque.
        self::assertCount(18, $ours);
        foreach ($ours as $name => $service) {
            self::assertTrue($service['read_only'] ?? false, "$name : système de fichiers modifiable.");
            self::assertSame(['ALL'], $service['cap_drop'] ?? null, "$name : capacités.");
            self::assertSame(['no-new-privileges:true'], $service['security_opt'] ?? null, "$name : nouveaux privilèges.");
        }
    }

    public function testEachApplicationIsPreparedOnceAndEachLongRunningContainerIsChecked(): void
    {
        $services = self::services();

        foreach (['orders', 'stock', 'payment', 'notification', 'bank'] as $app) {
            self::assertArrayHasKey("$app-migrate", $services);
        }
        foreach ($services as $name => $service) {
            // Mailpit a le contrôle de son image ; les préparations s'arrêtent d'elles-mêmes.
            if ('mailpit' !== $name && 'secrets' !== $name && !str_ends_with($name, '-migrate')) {
                self::assertArrayHasKey('healthcheck', $service, "$name n'a pas de contrôle de santé.");
                self::assertSame('unless-stopped', $service['restart'] ?? null, "$name ne redémarre pas.");
            }
        }
    }

    public function testPortsOpenOnThisMachineOnly(): void
    {
        $published = [];
        foreach (self::services() as $name => $service) {
            foreach ($service['ports'] ?? [] as $port) {
                self::assertStringStartsWith('127.0.0.1:', $port, $name);
                $published[] = $name;
            }
        }

        self::assertSame(['mailpit', 'orders', 'bank'], $published);
    }

    public function testTheDockerfileCopiesNeitherContractsNorTests(): void
    {
        $dockerfile = (string) file_get_contents('/Dockerfile');

        preg_match_all('/^FROM (\S+)/m', $dockerfile, $bases);
        self::assertStringContainsString('@sha256:', $bases[1][0]);
        self::assertStringContainsString('ARG APP_DIR', $dockerfile);
        self::assertDoesNotMatchRegularExpression('/^COPY [^\n]*(contracts|tests|\.env)/m', $dockerfile);
    }

    public function testTheSecretsFileIsNewPrivateAndNeverShown(): void
    {
        $directory = sys_get_temp_dir().'/secrets-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $file = "$directory/essai.env";
        $script = static function () use ($file): Process {
            $process = new Process(['bash', '/infra/creer-secrets.sh', $file]);
            $process->run();

            return $process;
        };

        try {
            $first = $script();
            self::assertSame(0, $first->getExitCode(), $first->getErrorOutput());
            clearstatcache();
            self::assertSame(0600, fileperms($file) & 0777);

            $written = (string) file_get_contents($file);
            preg_match_all('/^(\w+)=(.+)$/m', $written, $lines);
            $values = array_combine($lines[1], $lines[2]);
            self::assertEqualsCanonicalizing(self::secrets(), array_keys($values));
            // Toutes différentes, et acceptées par le contrôle.
            self::assertSame($values, array_unique($values));
            self::assertSame(0, self::check($values)->getExitCode());
            foreach ($values as $value) {
                self::assertStringNotContainsString($value, $first->getOutput().$first->getErrorOutput());
            }

            $second = $script();
            self::assertSame(1, $second->getExitCode(), 'Un fichier existant est écrasé.');
            self::assertStringEqualsFile($file, $written);
        } finally {
            @unlink($file);
            @rmdir($directory);
        }
    }

    public function testLocalSecretsAreNeverCommitted(): void
    {
        $lines = file('/depot.gitignore', \FILE_IGNORE_NEW_LINES) ?: [];

        self::assertContains('.env.local', $lines);
        self::assertSame('**/config/secrets/**/*.decrypt.private.php', end($lines));
    }
}
