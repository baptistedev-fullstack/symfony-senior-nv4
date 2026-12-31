<?php

namespace App\Tests;

use App\Databases;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * La documentation reste fidèle au projet : liens, extraits de code, routes, commandes, variables, services, relances, états,
 * versions et étapes de la CI sont comparés à la source, sans démarrer la pile. EventMapTest compare docs/evenements.md.
 *
 * Le dépôt est monté sous /depot, sans « .env.local » : voir « system-tests » dans compose.yaml. Les dépendances des
 * services doivent être installées, pour le journal des changements de Symfony.
 */
final class DocsConsistencyTest extends TestCase
{
    private const ROOT = '/depot';

    private const CONCEPT_FILES = [
        '01-decouper-en-services.md',
        '02-rabbitmq.md',
        '03-outbox.md',
        '04-inbox-et-idempotence.md',
        '05-la-saga.md',
        '06-compenser.md',
        '07-les-contrats.md',
        '08-le-webhook-signe.md',
        '09-les-pannes.md',
        '10-defendre-ce-choix.md',
    ];

    private const DIRECTORIES = ['.github', 'contracts', 'docker', 'docs', 'infra', 'services', 'tests', 'tools'];

    /** Ce que Git ignore, copies « nom 2.php » d'iCloud comprises. */
    private const IGNORED = '~(?:^|/)(?:vendor|var|node_modules|\.phpunit(?:\.\w+)?\.cache|\.DS_Store|\.env\.local|\.env\.\w+\.local|\.env\.local\.php|\.php-cs-fixer\.(?:php|cache)|phpunit\.xml|\.deptrac\.cache)$|/public/bundles$|/infection/[\w.-]+\.log$| \d+(?:\.\w+)*$~';

    /** Par nom de service Compose, le dossier de son code. */
    private const PROJECTS = [
        'orders' => 'services/orders',
        'stock' => 'services/stock',
        'payment' => 'services/payment',
        'notification' => 'services/notification',
        'bank' => 'tools/fake-bank',
        'system-tests' => 'tools/system-tests',
    ];

    public function testRequiredDocsExist(): void
    {
        foreach (['README', 'AGENTS', 'docs/arborescence', 'docs/versions', 'docs/base-de-donnees', 'docs/docker', 'docs/ci-cd', 'docs/git', 'docs/evenements', 'docs/formations/index'] as $name) {
            self::assertFileExists(self::ROOT."/$name.md");
        }
        self::assertSame(self::CONCEPT_FILES, array_values(array_filter(
            array_map(basename(...), glob(self::ROOT.'/docs/formations/[0-9][0-9]-*.md') ?: []),
            static fn (string $name): bool => 1 !== preg_match(self::IGNORED, $name),
        )));
    }

    // --- Liens, fichiers cités et extraits de code.

    public function testLinksAndAnchorsResolve(): void
    {
        $checked = 0;
        $broken = [];
        foreach (self::markdownFiles() as $file) {
            foreach (self::links($file) as $link) {
                ++$checked;
                [$path, $anchor] = explode('#', $link, 2) + [1 => ''];
                $target = '' === $path ? $file : \dirname($file).'/'.$path;
                if (!file_exists($target) || ('' !== $anchor && !\in_array($anchor, self::anchors($target), true))) {
                    $broken[] = self::fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(100, $checked);
        self::assertSame([], $broken);
    }

    /** Un chemin écrit en `code`, sans lien, existe aussi ; un nom de fichier seul existe quelque part. */
    public function testFilesCitedAsCodeExist(): void
    {
        // Absents exprès : créés par la personne, ou à ne jamais commiter.
        $elsewhere = ['.env.local', '.env.local.php'];
        $names = array_map(basename(...), self::files());
        $checked = 0;
        $missing = [];
        foreach (self::markdownFiles() as $file) {
            preg_match_all('/`([^`\n]+)`/', self::withoutFences($file), $matches);
            foreach (array_unique($matches[1]) as $code) {
                $isPath = 1 === preg_match('~^(?:'.implode('|', array_map(preg_quote(...), self::DIRECTORIES)).')/[\w./-]*$~', $code);
                $isName = 1 === preg_match('~^(?:[\w.-]+\.(?:yaml|yml|php|sh|js|lock|md|neon|xml|conf|twig)|\.env[\w.]*|Dockerfile|Caddyfile|LICENSE)$~', $code);
                if (!$isPath && !$isName || \in_array($code, $elsewhere, true)) {
                    continue;
                }
                ++$checked;
                if ($isPath ? !file_exists(self::ROOT.'/'.$code) : !\in_array($code, $names, true)) {
                    $missing[] = self::fromRoot($file).' : '.$code;
                }
            }
        }

        self::assertGreaterThan(30, $checked);
        self::assertSame([], $missing);
    }

    public function testEveryConceptFileLinksToTheCode(): void
    {
        foreach (self::CONCEPT_FILES as $name) {
            $links = self::links(self::ROOT.'/docs/formations/'.$name);
            self::assertNotEmpty(preg_grep('~^\.\./\.\./(?!docs/|README)~', $links), "$name ne renvoie vers aucun fichier du projet.");
        }
    }

    /**
     * Un extrait est copié d'un fichier que la même page met en lien. Une ligne « … » marque une coupe. Ce qui n'est pas
     * dans le projet commence par « Exemple ».
     */
    public function testCodeExcerptsAreCopiedFromTheSource(): void
    {
        $checked = 0;
        foreach (self::markdownFiles() as $file) {
            $sources = [];
            foreach (self::links($file) as $link) {
                $path = \dirname($file).'/'.strtok($link, '#');
                if (is_file($path) && !str_ends_with($path, '.md')) {
                    $sources[] = self::squash(self::contents($path));
                }
            }

            preg_match_all('/^```(?:php|yaml|sql|json)\n(.*?)^```/ms', self::contents($file), $excerpts);
            foreach ($excerpts[1] as $excerpt) {
                if (1 === preg_match('~^(?://|#|--) Exemple~', $excerpt)) {
                    continue;
                }
                $parts = array_map(self::squash(...), preg_split('~^\s*(?://|#|--) …$~m', $excerpt) ?: []);
                $found = array_filter($sources, static fn (string $source): bool => array_all($parts, static fn (string $part): bool => str_contains($source, $part)));
                self::assertNotEmpty($found, self::fromRoot($file)." : extrait absent des fichiers en lien.\n".$excerpt);
                ++$checked;
            }
        }

        self::assertGreaterThan(10, $checked);
    }

    /** docs/arborescence.md a un lien vers chaque fichier du dépôt ; les fiches ont leur liste dans le guide. */
    public function testEveryFileIsInTheTree(): void
    {
        $linked = array_map(static fn (string $link): string => self::fromRoot(self::ROOT.'/docs/'.strtok($link, '#')), self::links(self::ROOT.'/docs/arborescence.md'));
        $files = array_filter(self::files(), static fn (string $path): bool => 1 !== preg_match('~^docs/(?:formations/|arborescence\.md$)~', $path));

        // La racine est montée fichier par fichier : un nouveau venu n'est vu que par la liste de Git, donnée par « ./service ».
        $root = array_filter(explode("\n", (string) getenv('REPOSITORY_ROOT')));
        self::assertNotEmpty($root, 'Lancez ce test par ./service ou par un script de tests/, dans un dépôt Git.');
        self::assertSame([], array_values(array_filter($root, static fn (string $name): bool => !file_exists(self::ROOT.'/'.$name))), 'À monter sous /depot dans compose.yaml.');
        self::assertContains('.github/workflows/ci.yml', $files);
        self::assertSame([], array_values(array_diff($files, $linked)), 'Fichiers absents de docs/arborescence.md.');
    }

    // --- Ce qu'un lecteur ne doit pas trouver.

    /** Blocs de code compris : un exemple de terminal peut montrer un chemin ou une adresse. */
    public function testDocsHideWhatOnlyMattersToTheAuthor(): void
    {
        $patterns = [
            '/bapti(?!stedev-)/i' => 'le nom de la personne',
            '/\.(?:php|js|twig|yaml|yml|sh|md):\d+|#L\d+|\blignes? \d+\b/iu' => 'un numéro de ligne',
            '/\b\d+ (?:tests?|assertions?)\b/iu' => 'un nombre de tests, vite périmé',
            '/\x{2014}/u' => 'un tiret long',
            // « exemple.fr » est réservé aux exemples de la boutique.
            '/[\w.+-]+@(?!(?:[\w-]+\.)*exemple\.fr\b)[\w-]+\.\w+/' => 'une adresse e-mail',
            // Senior-Nv5 n'existe pas encore : son nom, sans lien.
            '~github\.com/[\w-]+/symfony-senior-nv5~' => 'un lien mort',
        ];

        $found = [];
        foreach (self::markdownFiles() as $file) {
            foreach ($patterns as $pattern => $label) {
                if (1 === preg_match($pattern, self::contents($file), $match)) {
                    $found[] = \sprintf('%s : %s (« %s »)', self::fromRoot($file), $label, $match[0]);
                }
            }
        }

        self::assertSame([], $found);
    }

    /** Le code, les scripts et les réglages aussi. Sauf ce test, qui écrit les motifs, et les « .lock », que Composer écrit. */
    public function testNoFileKeepsATraceOfTheWorksite(): void
    {
        $found = [];
        $read = 0;
        foreach (self::files() as $file) {
            if ('tools/system-tests/tests/DocsConsistencyTest.php' === $file || str_ends_with($file, '.lock')) {
                continue;
            }
            ++$read;
            if (1 === preg_match('~(?-i:/Users/)|/private/tmp|\b(?:Tasks? ?\d+|task-\d+|Rulings?|(?-i:T\d{1,2})|spike|brief)\b~i', self::read($file), $match)) {
                $found[] = "$file : « {$match[0]} »";
            }
        }

        self::assertGreaterThan(500, $read);
        self::assertSame([], $found);
    }

    // --- Ce que font les services.

    /** Les pages de chaque application, webhook compris. */
    public function testRoutesTableMatchesTheCode(): void
    {
        $expected = [];
        foreach (['Boutique' => 'services/orders/src', 'Paiement' => 'services/payment/src', 'Banque' => 'tools/fake-bank/src'] as $name => $directory) {
            foreach (self::phpFiles($directory) as $file) {
                preg_match_all("/#\[Route\('([^']+)'.*?methods: \['([A-Z', ]+)'\]\)\]/", self::contents($file), $routes, \PREG_SET_ORDER);
                foreach ($routes as [, $path, $methods]) {
                    $expected[] = "| $name | `$path` | `".str_replace("', '", '`, `', $methods).'` |';
                }
            }
        }
        $prefix = self::yaml('services/payment/config/routes/webhook.yaml')['webhook']['prefix'];
        foreach (array_keys(self::yaml('services/payment/config/packages/webhook.yaml')['webhook']['routing']) as $type) {
            $expected[] = "| Paiement | `$prefix/$type` | `POST` |";
        }
        preg_match_all('/^\| \w+ \| `\/[^`]*` \| [^|]+ \|/m', self::section('README.md', 'Les pages'), $rows);

        self::assertGreaterThan(10, \count($expected));
        self::assertEqualsCanonicalizing($expected, $rows[0]);
    }

    /** Les produits et les prix de Commande, et le stock que « app:stock:install » crée. */
    public function testInstalledShopTableMatchesTheCode(): void
    {
        $shop = self::read('services/orders/src/Domain/Shop.php');
        preg_match_all("/new Product\('([A-Z]+)', '([^']+)', (\d+)\)/", $shop, $products, \PREG_SET_ORDER);
        $stock = [];
        preg_match_all("/'([A-Z]+)' => (\d+)/", self::firstMatch('/const STOCK = \[(.+)\];/', self::read('services/stock/src/Infrastructure/Console/InstallStockCommand.php')), $levels, \PREG_SET_ORDER);
        foreach ($levels as [, $ref, $level]) {
            $stock[$ref] = $level;
        }
        $expected = [];
        foreach ($products as [, $ref, $name, $cents]) {
            $expected[] = \sprintf('| %s | `%s` | %d,%02d € | %d |', $name, $ref, intdiv((int) $cents, 100), (int) $cents % 100, $stock[$ref]);
        }
        preg_match_all('/^\| [^|]+ \| `[A-Z]+` \| .+ \|$/m', self::section('README.md', 'La boutique installée'), $rows);

        self::assertNotEmpty($expected);
        self::assertSame($expected, $rows[0]);
    }

    public function testStatesTablesMatchTheEnums(): void
    {
        foreach ([
            'Les états d\'une commande' => 'services/orders/src/Domain/OrderStatus.php',
            'Les états d\'un paiement' => 'services/payment/src/Domain/PaymentStatus.php',
            'Les états d\'une réservation' => 'services/stock/src/Domain/ReservationStatus.php',
        ] as $title => $enum) {
            self::assertSame(self::cases($enum), array_keys(self::table('docs/formations/05-la-saga.md', $title)), $title);
        }
        self::assertSame(self::cases('services/payment/src/Domain/RefundStatus.php'), array_keys(self::table('docs/formations/06-compenser.md', 'Les états d\'un remboursement')));
        self::assertSame(self::cases('services/orders/src/Domain/RefusalReason.php'), array_keys(self::table('docs/formations/06-compenser.md', 'Les raisons d\'un refus')));
    }

    public function testRulesMatchTheCode(): void
    {
        $rules = self::section('README.md', 'Les règles de la boutique');
        self::assertStringContainsString('de 1 à '.self::firstMatch('/MAX_QUANTITY = (\d+)/', self::read('services/orders/src/Domain/OrderLine.php')).' exemplaires', $rules);
        self::assertStringContainsString(self::firstMatch("/CANCELLATION_DELAY = 'PT(\d+)H'/", self::read('services/orders/src/Domain/Order.php')).' heures', $rules);
        self::assertStringContainsString(self::firstMatch('/PAYMENT_DELAY:-PT(\d+)M/', self::read('compose.prod.yaml')).' minutes', $rules);
        self::assertStringContainsString('Pendant '.((int) self::firstMatch('/timestamp_tolerance: (\d+)/', self::read('services/payment/config/packages/webhook.yaml')) / 60).' minutes, elle le pourrait encore', self::read('docs/formations/08-le-webhook-signe.md'));
    }

    // --- Messagerie.

    /** Fiche 9 : chaque file relue par un worker, ses relances et ses attentes. */
    public function testRetriesTableMatchesTheSettings(): void
    {
        $expected = [];
        foreach (Databases::SERVICES as $service) {
            foreach (self::yaml("services/$service/config/packages/messenger.yaml")['messenger']['transports'] as $name => $transport) {
                $strategy = $transport['retry_strategy'] ?? null;
                if (null === $strategy) {
                    continue;
                }
                $line = \sprintf('%s | %s', number_format($strategy['max_retries'], 0, ',', ' '), self::delays($strategy));
                // Le même transport a les mêmes réglages dans chaque service.
                self::assertSame($expected[$name] ?? $line, $line, "$service, $name");
                $expected[$name] = $line;
            }
        }
        preg_match_all('/^\| `(\w+)` \| ([^|]+ \| [^|]+) \|/m', self::section('docs/formations/09-les-pannes.md', 'Les relances'), $rows);

        self::assertCount(6, $expected);
        self::assertSameTable($expected, array_combine($rows[1], $rows[2]));
    }

    /** Un réglage cité « `nom: valeur` » dans une fiche est, tel quel, dans un fichier que cette fiche met en lien. */
    public function testCitedSettingsAreInTheLinkedFiles(): void
    {
        $checked = 0;
        $wrong = [];
        foreach (self::markdownFiles() as $file) {
            $sources = '';
            foreach (self::links($file) as $link) {
                $path = \dirname($file).'/'.strtok($link, '#');
                $sources .= is_file($path) && !str_ends_with($path, '.md') ? self::squash(self::contents($path))."\n" : '';
            }
            // Un message de commit a la même forme : « feat: … ».
            preg_match_all('/`((?!(?:feat|fix|test|ci|docs|chore|refactor): )[a-z][\w.-]+: [^`]+)`/', self::withoutFences($file), $settings);
            foreach ($settings[1] as $setting) {
                ++$checked;
                // JSON ou YAML : avec ou sans guillemets autour du nom.
                if (!str_contains(str_replace(['"', "'"], '', $sources), str_replace(['"', "'"], '', self::squash($setting)))) {
                    $wrong[] = self::fromRoot($file).' : '.$setting;
                }
            }
        }

        self::assertGreaterThan(5, $checked);
        self::assertSame([], $wrong);
    }

    /** Un échangeur, une file ou un compte cité existe dans les définitions de RabbitMQ. */
    public function testCitedExchangesAndQueuesExist(): void
    {
        $definitions = json_decode(self::read('infra/rabbitmq/definitions.template.json'), true, flags: \JSON_THROW_ON_ERROR);
        $names = [...array_column($definitions['exchanges'], 'name'), ...array_column($definitions['queues'], 'name')];
        preg_match_all('/`((?:events|retry|delays|delay)_[a-z0-9_]+)`/', self::everything(), $cited);

        self::assertGreaterThan(4, \count(array_unique($cited[1])));
        self::assertSame([], array_values(array_diff(array_unique($cited[1]), $names)));
    }

    // --- Versions et images.

    public function testVersionsMatchTheLockFiles(): void
    {
        $versions = self::read('docs/versions.md');
        $expected = [];
        foreach (self::PROJECTS as $directory) {
            $composer = json_decode(self::read("$directory/composer.json"), true, flags: \JSON_THROW_ON_ERROR);
            $lock = json_decode(self::read("$directory/composer.lock"), true, flags: \JSON_THROW_ON_ERROR);
            $locked = array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
            foreach (array_keys([...$composer['require'], ...$composer['require-dev']]) as $package) {
                if (str_contains($package, '/')) {
                    $expected[$package][$locked[$package]] = true;
                }
            }
        }
        $expected = array_map(static function (array $found): string {
            $found = array_keys($found);
            sort($found);

            return implode(', ', $found);
        }, $expected);
        preg_match_all('/^\| `([\w.-]+\/[\w.-]+)` \| ([^|]+) \|/m', $versions, $rows);
        self::assertSameTable($expected, array_combine($rows[1], $rows[2]));

        $dockerfile = self::read('Dockerfile');
        self::assertStringContainsString('| FrankenPHP | '.self::firstMatch('/dunglas\/frankenphp:([\d.]+)-php/', $dockerfile).' |', $versions);
        self::assertStringContainsString('| PHP | '.self::firstMatch('/\(PHP ([\d.]+)\)/', $dockerfile).' |', $versions);
        self::assertStringContainsString('| Symfony | '.json_decode(self::read('services/orders/composer.json'), true)['extra']['symfony']['require'].' |', $versions);
    }

    public function testPinnedImagesAndActionsAreListed(): void
    {
        $versions = self::read('docs/versions.md');
        $digests = [];
        foreach (['Dockerfile', 'compose.yaml', 'compose.prod.yaml', ...preg_grep('~^tests/[\w-]+\.sh$~', self::files()) ?: []] as $file) {
            $content = self::read($file);
            preg_match_all('/([\w\/-]+)@sha256:([0-9a-f]{12})/', $content, $images, \PREG_SET_ORDER);
            foreach ($images as [, $name, $digest]) {
                // L'étiquette est en commentaire, sur la ligne qui précède l'empreinte.
                $tag = self::firstMatch('~# (?:Étiquette correspondante : )?'.preg_quote($name, '~').':([\w.-]+).*\n(?:#.*\n)*.*@sha256:'.$digest.'~', $content);
                self::assertSame($digests[$digest] ?? "$name:$tag", "$name:$tag", $file);
                $digests[$digest] = "$name:$tag";
            }
        }
        preg_match_all('/^\| `([^`]+)` \| `([0-9a-f]{12})` \|/m', $versions, $rows);
        self::assertSameTable($digests, array_combine($rows[2], $rows[1]));

        preg_match_all('/uses: ([\w\/-]+)@[0-9a-f]{40} # (v[\d.]+)/', self::read('.github/workflows/ci.yml'), $actions, \PREG_SET_ORDER);
        self::assertNotEmpty($actions);
        foreach ($actions as [, $action, $version]) {
            self::assertStringContainsString("`$action` $version", $versions);
        }
    }

    /** La version où le journal du paquet annonce l'élément pour la première fois. */
    public function testVersionsOfTheNoveltiesMatchTheChangelogs(): void
    {
        $versions = self::read('docs/versions.md');
        foreach ([
            ['`outbox`', 'Messenger', 'messenger', 'Add `OutboxStamp`, `OutboxSender` and the `outbox` option of transports'],
            ['`inbox`', 'Messenger', 'messenger', 'Add `InboxInterface`, `InboxMiddleware` and the `inbox` option of transports'],
            ['`interop_serializer`', 'Messenger', 'messenger', 'Add `InteropSerializer`, the `messenger.transport.interop_serializer` service'],
            ['`identity_stamps`', 'Messenger', 'messenger', 'Add `CorrelationStamp`, `MessageIdStamp` and `CausationStamp`'],
            ['`cooldown_strategy`', 'Messenger', 'messenger', 'Add the `cooldown_strategy` option of transports'],
            ['`DispatchOnFailureStamp`', 'Messenger', 'messenger', 'Add `DispatchOnFailureStamp`'],
            ['`reject_redelivered_messages`', 'Messenger', 'messenger', 'Add the `messenger.reject_redelivered_messages` option'],
            ['`#[AsMessageMiddleware]`', 'Messenger', 'messenger', 'Add `#[AsMessageMiddleware]`'],
            ['`ChainStamp`', 'Messenger', 'messenger', 'Add `ChainStamp`'],
            ['`messenger:`', 'Messenger', 'messenger', 'Add `MessengerBundle`'],
            ['`signature_format`', 'Webhook', 'webhook', 'Add support for the [Standard Webhooks]'],
            ['`AsRemoteEventConsumer`', 'RemoteEvent', 'remote-event', 'Add the component'],
            ['jetons CSRF', 'FrameworkBundle', 'framework-bundle', 'Add `framework.csrf_protection.stateless_token_ids`'],
        ] as [$element, $component, $package, $announcement]) {
            $since = null;
            foreach (explode("\n", self::read("services/payment/vendor/symfony/$package/CHANGELOG.md")) as $line) {
                if (1 === preg_match('/^\d+\.\d+$/', $line)) {
                    $since = $line;
                }
                if (str_starts_with($line, " * $announcement")) {
                    break;
                }
            }
            self::assertStringStartsWith(" * $announcement", $line, "$package : annonce introuvable.");
            self::assertMatchesRegularExpression('/^\|.*'.preg_quote($element, '/').".*\\| $component $since \\|/m", $versions, $element);
        }
    }

    // --- Docker, commandes et CI.

    /** Les variables que lit compose.prod.yaml, avec leur valeur par défaut, puis celles du développement seul. */
    public function testComposeVariablesMatchTheFiles(): void
    {
        $production = ['SYMFONY_TRUSTED_PROXIES' => 'aucune'] + self::variables('compose.prod.yaml');
        self::assertSame('**obligatoire**', $production['ORDERS_APP_SECRET']);
        self::assertSameTable($production, self::table('docs/docker.md', 'Les variables de la production'));

        $development = array_diff_key(self::variables('compose.yaml'), $production);
        self::assertSameTable($development, self::table('docs/docker.md', 'Les variables du développement'));
    }

    /** Une variable citée dans une page est lue ou écrite quelque part. */
    public function testCitedVariablesExist(): void
    {
        $source = '';
        foreach (self::files() as $file) {
            if (1 === preg_match('~(?:^|/)(?:compose[\w.]*\.yaml|\.env[\w.]*|Dockerfile|Caddyfile|ci\.yml|[\w-]+\.sh|[\w-]+\.js)$~', $file)) {
                $source .= self::read($file);
            }
        }
        preg_match_all('/(?:`|^|\s)([A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+)(?==|`)/m', self::everything(), $cited);

        self::assertGreaterThan(25, \count(array_unique($cited[1])));
        self::assertSame([], array_values(array_filter(array_unique($cited[1]), static fn (string $name): bool => 1 !== preg_match('/\b'.$name.'\b/', $source))));
    }

    public function testServicesTableMatchesTheFiles(): void
    {
        $expected = [];
        foreach (['compose.yaml' => 0, 'compose.prod.yaml' => 1] as $file => $column) {
            foreach (self::yaml($file)['services'] as $name => $settings) {
                $expected[$name] ??= ['non', 'non'];
                $expected[$name][$column] = match ($settings['profiles'] ?? null) {
                    ['tools'] => 'à la demande',
                    ['traces'] => 'avec les traces',
                    default => 'oui',
                };
            }
        }
        preg_match_all('/^\| `([\w-]+)` \| ([^|]+ \| [^|]+) \|/m', self::section('docs/docker.md', 'Les services'), $rows);

        self::assertSameTable(array_map(static fn (array $columns): string => implode(' | ', $columns), $expected), array_combine($rows[1], $rows[2]));
    }

    /** Une commande citée existe : scripts de Composer, commandes du projet, gestes des essais, scripts, noms de services. */
    public function testCitedCommandsExist(): void
    {
        $all = self::everything();

        preg_match_all('~\./service ([\w-]+) composer ([a-z:]+)~', $all, $scripts, \PREG_SET_ORDER);
        self::assertNotEmpty($scripts);
        foreach ($scripts as [$command, $name, $script]) {
            self::assertArrayHasKey($name, self::PROJECTS, $command);
            $known = [...array_keys(json_decode(self::read(self::PROJECTS[$name].'/composer.json'), true)['scripts']), 'install', 'audit', 'validate', 'update', 'require'];
            self::assertContains($script, $known, $command);
        }

        $existing = [];
        foreach (self::PROJECTS as $directory) {
            foreach (self::phpFiles("$directory/src") as $file) {
                preg_match_all("/#\[AsCommand\((?:name: )?'(app:[a-z:]+)'/", self::contents($file), $names);
                array_push($existing, ...$names[1]);
            }
        }
        preg_match_all('/\bapp:[a-z]+:[a-z]+/', $all, $commands);
        self::assertEqualsCanonicalizing($existing, array_values(array_unique($commands[0])), 'Commandes de console citées');

        preg_match_all('~bin/parcours ([a-z-]+)~', $all, $gestures);
        preg_match_all('~^ +bin/parcours ([a-z-]+)~m', self::read('tools/system-tests/bin/parcours'), $known);
        self::assertNotEmpty($gestures[1]);
        self::assertSame([], array_values(array_diff($gestures[1], $known[1])));

        preg_match_all('~bash ((?:tests|infra)/[\w/-]+\.sh)~', $all, $checks);
        self::assertNotEmpty($checks[1]);
        foreach ($checks[1] as $script) {
            self::assertFileExists(self::ROOT.'/'.$script);
        }

        $services = array_keys(self::yaml('compose.yaml')['services'] + self::yaml('compose.prod.yaml')['services']);
        preg_match_all('~docker compose(?: -\S+(?: [\w./-]+\.yaml| traces)?)* (stop|start|restart|kill|pause|unpause|logs|exec|up)((?: [\w=.-]+)+)~', $all, $gestures, \PREG_SET_ORDER);
        self::assertGreaterThan(10, \count($gestures));
        foreach ($gestures as [$command, $verb, $words]) {
            $names = array_values(array_filter(explode(' ', trim($words)), static fn (string $word): bool => !str_starts_with($word, '-') && 1 !== preg_match('/^[\w-]+=\S+$|^\d+$/', $word)));
            foreach ('exec' === $verb ? \array_slice($names, 0, 1) : $names as $name) {
                self::assertContains($name, $services, $command);
            }
        }
    }

    public function testStepsOfTheCiAreListed(): void
    {
        $scripts = [];
        foreach (self::yaml('.github/workflows/ci.yml')['jobs'] as $job => $settings) {
            preg_match_all('/^\| (?!Étape \||Script \||-)([^|]+) \| [^|]+ \|$/m', self::section('docs/ci-cd.md', "`$job`"), $rows);
            $steps = array_values(array_filter(array_column($settings['steps'], 'name')));
            self::assertSame($steps, array_values(array_filter($rows[1], static fn (string $cell): bool => !str_starts_with($cell, '['))), $job);
            foreach ($settings['strategy']['matrix']['include'] ?? [] as $row) {
                $scripts[] = $row['script'].'.sh';
            }
        }

        self::assertNotEmpty($scripts);
        preg_match_all('/^\| \[([\w-]+\.sh)\]/m', self::section('docs/ci-cd.md', '`essais`'), $listed);
        self::assertSame($scripts, $listed[1]);
        self::assertStringContainsString(self::firstMatch('/couverture\.xml" (\d+)$/m', self::read('.github/workflows/ci.yml')).' %', self::read('docs/ci-cd.md'));
    }

    /** Une étape oubliée ou déplacée laisserait un lecteur devant une pile qui ne démarre pas. */
    public function testReadmeStartsWithThePublishedImages(): void
    {
        $start = self::section('README.md', 'Démarrage avec les images publiées');
        $previous = -1;
        foreach (['git clone', 'bash infra/creer-secrets.sh', 'export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=', 'docker compose up -d --wait', 'http://127.0.0.1:8084', 'http://127.0.0.1:8086', 'PAYMENT_DELAY=PT1M', 'docker compose down'] as $step) {
            $position = strpos($start, $step);
            self::assertIsInt($position, "Le démarrage doit contenir « $step ».");
            self::assertGreaterThan($previous, $position, "« $step » vient trop tôt.");
            $previous = $position;
        }
        self::assertStringContainsString(self::firstMatch('/\$\{IMAGE_PREFIX:-([^}]+)\}/', self::read('compose.prod.yaml')), self::read('docs/docker.md'));
    }

    /** La fiche 10 annonce des quantités de code : à 10 % près, pour ne pas les corriger à chaque fichier. */
    public function testTheAnnouncedCostIsTrue(): void
    {
        $files = 0;
        $lines = 0;
        foreach (Databases::SERVICES as $service) {
            foreach (self::phpFiles("services/$service/src") as $file) {
                ++$files;
                $lines += substr_count(self::contents($file), "\n");
            }
        }
        $page = self::read('docs/formations/10-defendre-ce-choix.md');
        $said = static fn (string $row): int => (int) str_replace(' ', '', self::firstMatch('/^\| '.preg_quote($row, '/').' \| [^|]+ \| ([\d ]+) \|$/m', $page));
        self::assertEqualsWithDelta($files, $said('Fichiers PHP des services, dans `src/`'), $files / 10);
        self::assertEqualsWithDelta($lines, $said('Lignes de ces fichiers'), $lines / 10);
    }

    // --- Outils.

    /**
     * Les variables d'un fichier Compose, et leur valeur par défaut.
     *
     * @return array<string, string>
     */
    private static function variables(string $file): array
    {
        $found = [];
        $content = (string) preg_replace('/^\s*#.*$/m', '', self::read($file));
        // Deux fois : une valeur par défaut peut en contenir une autre.
        preg_match_all('/\$\{([A-Z_]+):([-?])((?:[^{}]|\$\{[^{}]*\})*)\}/', $content, $outer, \PREG_SET_ORDER);
        preg_match_all('/\$\{([A-Z_]+):([-?])([^{}]*)\}/', $content, $inner, \PREG_SET_ORDER);
        foreach ([...$inner, ...$outer] as [, $name, $operator, $value]) {
            $found[$name] = '?' === $operator ? '**obligatoire**' : ('' === $value ? 'vide' : "`$value`");
        }
        self::assertNotEmpty($found);

        return $found;
    }

    /**
     * Les attentes d'une stratégie : toutes, ou, sans fin prévue, jusqu'à la plus longue.
     *
     * @param array{max_retries: int, delay: int, multiplier: int, max_delay?: int} $strategy
     */
    private static function delays(array $strategy): string
    {
        $endless = $strategy['max_retries'] > 1000;
        $longest = $strategy['max_delay'] ?? \PHP_INT_MAX;
        $delays = [];
        for ($retry = 0; $retry < min($strategy['max_retries'], 20); ++$retry) {
            $delay = min($strategy['delay'] * $strategy['multiplier'] ** $retry, $longest);
            if ($endless && $delay === array_last($delays)) {
                break;
            }
            $delays[] = $delay;
        }
        $text = array_map(static fn (int $delay): string => str_replace('.', ',', (string) ($delay / 1000)), $delays);
        $last = array_pop($text);

        return ([] === $text ? '' : implode(', ', $text).($endless ? ', puis ' : ' et ')).$last.' s';
    }

    /** @return list<string> */
    private static function cases(string $enum): array
    {
        preg_match_all("/^ +case \w+ = '([\w-]+)';/m", self::read($enum), $cases);
        self::assertNotEmpty($cases[1], $enum);

        return $cases[1];
    }

    /**
     * Les lignes d'un tableau dont la première colonne est du `code` : cette colonne, puis la deuxième.
     *
     * @return array<string, string>
     */
    private static function table(string $file, string $title): array
    {
        preg_match_all('/^\| `([\w.-]+)` \| (.+?) \|/m', self::section($file, $title), $rows);

        return array_combine($rows[1], $rows[2]);
    }

    /**
     * @param array<string, string> $expected
     * @param array<string, string> $actual
     */
    private static function assertSameTable(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
    }

    /** Le texte d'un titre jusqu'au titre suivant de même niveau ou plus haut. */
    private static function section(string $file, string $title): string
    {
        // Les commentaires « # » des blocs de code ne sont pas des titres.
        $level = 0;
        $fence = false;
        $text = '';
        foreach (explode("\n", self::read($file)) as $line) {
            $fence = str_starts_with($line, '```') ? !$fence : $fence;
            if (!$fence && 1 === preg_match('/^(#+) (.+)$/', $line, $heading)) {
                if (0 === $level && $heading[2] === $title) {
                    $level = \strlen($heading[1]);
                    continue;
                }
                if ($level > 0 && \strlen($heading[1]) <= $level) {
                    break;
                }
            }
            $text .= 0 === $level ? '' : $line."\n";
        }
        self::assertGreaterThan(0, $level, "$file : « $title » introuvable.");

        return $text;
    }

    private static function firstMatch(string $pattern, string $subject): string
    {
        self::assertSame(1, preg_match($pattern, $subject, $match), "Introuvable : $pattern");

        return $match[1];
    }

    /**
     * Tous les fichiers du dépôt, depuis sa racine, sans ce que Git ignore.
     *
     * @return list<string>
     */
    private static function files(): array
    {
        static $files = null;
        if (null !== $files) {
            return $files;
        }
        $files = [];
        $tree = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => 1 !== preg_match(self::IGNORED, $file->getPathname()),
        ));
        foreach ($tree as $file) {
            $files[] = substr($file->getPathname(), \strlen(self::ROOT) + 1);
        }
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private static function phpFiles(string $directory): array
    {
        return array_values(array_map(
            static fn (string $file): string => self::ROOT.'/'.$file,
            array_filter(self::files(), static fn (string $file): bool => str_starts_with($file, "$directory/") && str_ends_with($file, '.php')),
        ));
    }

    /** @return list<string> */
    private static function markdownFiles(): array
    {
        $files = array_values(array_map(
            static fn (string $file): string => self::ROOT.'/'.$file,
            array_filter(self::files(), static fn (string $file): bool => str_ends_with($file, '.md')),
        ));
        self::assertNotEmpty($files);

        return $files;
    }

    private static function everything(): string
    {
        return implode("\n", array_map(self::contents(...), self::markdownFiles()));
    }

    /**
     * Les cibles des liens vers le dépôt, sans les adresses https.
     *
     * @return list<string>
     */
    private static function links(string $file): array
    {
        preg_match_all('/\]\(([^)\s]+)\)/', self::withoutFences($file), $matches);

        return array_values(array_filter($matches[1], static fn (string $target): bool => !str_contains($target, '://')));
    }

    /**
     * Les ancres que GitHub donne aux titres : minuscules, ponctuation retirée, espaces en tirets.
     *
     * @return list<string>
     */
    private static function anchors(string $file): array
    {
        preg_match_all('/^#{1,6} +(.+)$/m', self::withoutFences($file), $matches);

        return array_map(static fn (string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', mb_strtolower(trim($heading)))), $matches[1]);
    }

    private static function withoutFences(string $file): string
    {
        return (string) preg_replace('/^ *```.*?^ *```/ms', '', self::contents($file));
    }

    /** Sans les espaces, qui changent avec le retrait. */
    private static function squash(string $code): string
    {
        return (string) preg_replace('/\s+/', '', $code);
    }

    private static function fromRoot(string $file): string
    {
        return substr(realpath($file) ?: $file, \strlen(self::ROOT) + 1);
    }

    /** @return array<string, mixed> */
    private static function yaml(string $file): array
    {
        return Yaml::parse(self::read($file), Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_CONSTANT);
    }

    private static function read(string $file): string
    {
        return self::contents(self::ROOT.'/'.$file);
    }

    private static function contents(string $path): string
    {
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
