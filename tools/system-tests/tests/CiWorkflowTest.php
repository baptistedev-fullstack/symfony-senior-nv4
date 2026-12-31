<?php

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Les règles de sécurité de la CI, et aucun contrôle oublié ni toléré. Le reste du workflow peut changer sans toucher à
 * ce test. Les fichiers du dépôt sont montés à la racine du conteneur : voir « system-tests » dans compose.yaml.
 */
final class CiWorkflowTest extends TestCase
{
    private const ON_RELEASE = "github.event_name == 'push' && (github.ref == 'refs/heads/main' || startsWith(github.ref, 'refs/tags/v'))";

    /** Les seules conditions permises à une étape, et quand elles sont vraies. */
    private const CONDITIONS = [
        "matrix.nom != 'system-tests'" => ['orders', 'stock', 'payment', 'notification', 'bank'],
        "matrix.nom != 'system-tests' && matrix.nom != 'bank'" => ['orders', 'stock', 'payment', 'notification'],
    ];

    public function testItRunsOnlyForMainVersionsAndPullRequests(): void
    {
        $workflow = $this->workflow();
        // Symfony lit « on » comme un texte, et non comme « true ».
        self::assertSame(['push' => ['branches' => ['main'], 'tags' => ['v*.*.*']], 'pull_request' => null], $workflow['on']);
    }

    /** GitHub exige « quality » et « docker » : un job sauté y compterait comme réussi, s'ils ne le disaient pas eux-mêmes. */
    #[DataProvider('requiredJobs')]
    public function testARequiredJobFailsUnlessEverythingBeforeSucceeded(string $name, string $before): void
    {
        $job = $this->jobs()[$name];
        self::assertArrayNotHasKey('name', $job, 'Le contrôle exigé porte le nom du job.');
        self::assertArrayNotHasKey('strategy', $job);
        self::assertSame('always()', $job['if']);
        self::assertCount(1, $job['steps']);
        $needs = (array) $job['needs'];
        self::assertSame(explode(' ', $before), $needs);

        /** @var array<string, string> $results */
        $results = $job['steps'][0]['env'];
        self::assertSame(array_map(static fn (string $need): string => "\${{ needs.$need.result }}", $needs), array_values($results));
        $all = array_fill_keys(array_keys($results), 'success');
        self::assertSame(0, $this->runScript($job['steps'][0]['run'], $all));
        foreach (array_keys($results) as $variable) {
            foreach (['failure', 'cancelled', 'skipped', ''] as $result) {
                self::assertNotSame(0, $this->runScript($job['steps'][0]['run'], [$variable => $result] + $all), "$variable : « $result »");
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function requiredJobs(): iterable
    {
        yield 'quality' => ['quality', 'service'];
        yield 'docker' => ['docker', 'images essais'];
    }

    public function testPublishNeverBuildsAndChecksTheTestedImages(): void
    {
        $publish = $this->jobs()['publish'];

        self::assertSame("github.repository == 'baptistedev-fullstack/symfony-senior-nv4' && ".self::ON_RELEASE, $publish['if']);
        self::assertEqualsCanonicalizing(['quality', 'docker', 'images'], $publish['needs']);
        self::assertSame('${{ steps.images.outputs.identifiants }}', $this->jobs()['images']['outputs']['identifiants']);

        $check = null;
        foreach ($publish['steps'] as $index => $step) {
            $run = $step['run'] ?? '';
            self::assertDoesNotMatchRegularExpression('/\b(build|buildx|bake|compose|commit|import|construire-images)\b/', $run);
            // Une liste fermée : ni « docker push », réservé à envoyer-image.sh, ni « docker pull » ou « docker run » d'une autre image.
            self::assertDoesNotMatchRegularExpression('/\bdocker\s+(?!(?:load|tag|login|logout)\s)/', $run);
            self::assertStringNotContainsString('build-push-action', $step['uses'] ?? '');
            if (str_contains($run, 'docker load')) {
                $check = $index;
            } elseif (str_contains($run, 'envoyer-image.sh')) {
                self::assertNotNull($check, 'Les images sont vérifiées avant d’être envoyées.');
            }
        }
        self::assertNotNull($check);
        self::assertArrayNotHasKey('if', $publish['steps'][$check]);

        // Les mêmes gestes dans « essais » : ce qui est essayé est aussi ce qui a été construit.
        $steps = array_values(array_filter($this->jobs()['essais']['steps'], static fn (array $step): bool => str_contains($step['run'] ?? '', 'docker load')));
        self::assertCount(1, $steps);
        foreach ([$publish['steps'][$check], $steps[0]] as $step) {
            self::assertSame('${{ needs.images.outputs.identifiants }}', $step['env']['CONSTRUITES']);
            $built = self::identifiers('a');
            self::assertSame(0, $this->check($step['run'], $built, $built));
            self::assertNotSame(0, $this->check($step['run'], $built, self::identifiers('b')), 'D’autres images.');
            self::assertNotSame(0, $this->check($step['run'], '', ''), 'Aucun identifiant.');
        }
    }

    /** « sha-… » vient de main seulement : une version construit d'autres images du même commit, et la remplacerait. */
    public function testWhatPublishSends(): void
    {
        $sha = 'sha-'.str_repeat('c', 7);
        $head = str_repeat('c', 40);

        self::assertSame([$sha, 'latest'], $this->tagsSentBy('branch', 'main', $head));
        self::assertSame([$sha], $this->tagsSentBy('branch', 'main', str_repeat('d', 40)), 'Main a avancé.');
        self::assertSame(['1.2.3'], $this->tagsSentBy('tag', 'v1.2.3', $head));
        foreach (['v1.2.3-rc.1', 'v1.2', 'v1.2.3.4', 'vraiment'] as $other) {
            self::assertNull($this->tagsSentBy('tag', $other, $head), $other);
        }
    }

    public function testOnlyPublishCanWritePackages(): void
    {
        // Un autre fichier aurait ses propres droits.
        self::assertSame(['ci.yml'], array_values(array_diff(scandir('/.github/workflows') ?: [], ['.', '..'])));
        self::assertSame(['contents' => 'read'], $this->workflow()['permissions']);

        $permissions = array_map(static fn (array $job): mixed => $job['permissions'] ?? null, $this->jobs());
        self::assertSame(['contents' => 'read', 'packages' => 'write'], $permissions['publish']);
        unset($permissions['publish']);
        self::assertSame([], array_filter($permissions, static fn (mixed $own): bool => null !== $own), 'Les autres jobs gardent les droits du workflow.');
    }

    /** Sinon, checkout laisse le jeton de GitHub dans .git, à la portée de toutes les étapes suivantes. */
    public function testNoCheckoutKeepsTheToken(): void
    {
        $checkouts = 0;
        foreach ($this->jobs() as $name => $job) {
            foreach ($job['steps'] as $step) {
                if (str_starts_with($step['uses'] ?? '', 'actions/checkout@')) {
                    self::assertFalse($step['with']['persist-credentials'] ?? null, $name);
                    ++$checkouts;
                }
            }
        }
        self::assertGreaterThanOrEqual(4, $checkouts);
    }

    /** Le titre d'une pull request ou le nom d'une branche, collé dans un script, y serait exécuté. */
    public function testNothingFromOutsideIsWrittenIntoAScript(): void
    {
        $allowed = '/^\$\{\{ (?:needs\.\w+\.(?:result|outputs\.identifiants)|matrix\.\w+|runner\.temp|secrets\.GITHUB_TOKEN)(?: \}\}|(?= ))/';
        foreach ($this->jobs() as $name => $job) {
            foreach ($job['steps'] as $step) {
                self::assertStringNotContainsString('${{', $step['run'] ?? '', $name);
                foreach ([...$step['env'] ?? [], ...$job['env'] ?? []] as $value) {
                    if (str_contains((string) $value, '${{')) {
                        self::assertMatchesRegularExpression($allowed, $value, $name);
                    }
                }
                self::assertSame('publish' === $name && str_contains($step['run'] ?? '', 'docker login'), str_contains(serialize($step), 'secrets.'), "$name : le jeton ne sert qu’à se connecter au registre.");
            }
        }
        self::assertSame(1, substr_count($this->read('/.github/workflows/ci.yml'), 'secrets.'));
    }

    public function testEveryActionAndImageIsPinned(): void
    {
        preg_match_all('/^\s*(?:- )?uses:\s*(.+)$/m', $this->read('/.github/workflows/ci.yml'), $actions);
        self::assertNotEmpty($actions[1]);
        foreach ($actions[1] as $action) {
            self::assertMatchesRegularExpression('/^[\w.\/-]+@[0-9a-f]{40} # v\d+\.\d+\.\d+$/', $action);
        }

        $images = [];
        foreach (['/compose.yaml', '/compose.prod.yaml', '/tests/compose.essais.yaml'] as $file) {
            array_push($images, ...array_column(Yaml::parseFile($file)['services'], 'image'));
        }
        $dockerfile = $this->read('/Dockerfile');
        preg_match_all('/^FROM (?:--\S+ )*(\S+)/m', $dockerfile, $bases);
        preg_match_all('/ AS (\S+)$/m', $dockerfile, $stages);
        array_push($images, ...array_diff($bases[1], $stages[1]));
        // Une image nommée dans un script : « nom/image », ou « image@… » du catalogue officiel.
        $scripts = '';
        foreach ([...glob('/tests/*.sh') ?: [], '/.github/workflows/ci.yml'] as $script) {
            $scripts .= $this->read($script);
        }
        preg_match_all('~\b((?:grafana|aquasec)/[\w-]+\S*?|registry[@:]\S+?)["\'\s]~', (string) preg_replace('/^\s*#.*$/m', '', $scripts), $named);
        self::assertGreaterThanOrEqual(3, \count(array_unique($named[1])), 'k6, Trivy et le registre d’essai.');
        array_push($images, ...$named[1]);

        // Les images construites ici n'ont pas d'empreinte connue d'avance.
        $external = array_filter($images, static fn (string $image): bool => 'senior-nv4-dev' !== $image && !str_starts_with($image, '${IMAGE_PREFIX'));
        self::assertGreaterThanOrEqual(9, \count($external));
        foreach ($external as $image) {
            self::assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}$/', $image);
        }
        foreach ($this->jobs() as $name => $job) {
            self::assertArrayNotHasKey('container', $job, $name);
            self::assertArrayNotHasKey('services', $job, $name);
        }
    }

    public function testEveryScanExceptionHasAReasonAndAnEndDate(): void
    {
        $sections = Yaml::parseFile('/.trivyignore.yaml', Yaml::PARSE_DATETIME);
        self::assertIsArray($sections);
        self::assertArrayHasKey('vulnerabilities', $sections);

        $latest = new \DateTimeImmutable('today +30 days', new \DateTimeZone('UTC'));
        foreach ($sections as $section => $exceptions) {
            foreach ($exceptions as $exception) {
                $name = $section.' : '.($exception['id'] ?? '?');
                self::assertNotSame('', trim($exception['statement'] ?? ''), "$name : la raison manque.");
                self::assertInstanceOf(\DateTimeInterface::class, $exception['expired_at'] ?? null, "$name : la date de fin manque.");
                self::assertLessThanOrEqual($latest, $exception['expired_at'], "$name : 30 jours au plus.");
            }
        }
    }

    public function testNoJobNorStepCanBeSkippedOrForgiven(): void
    {
        // « bash » écrit en toutes lettres : GitHub ajoute alors « -eo pipefail ».
        self::assertSame(['run' => ['shell' => 'bash']], $this->workflow()['defaults']);

        foreach ($this->jobs() as $name => $job) {
            self::assertArrayNotHasKey('continue-on-error', $job, $name);
            self::assertArrayNotHasKey('defaults', $job, $name);
            self::assertArrayHasKey('timeout-minutes', $job, $name);
            // Contrôlés plus haut, à la lettre.
            if (!\in_array($name, ['publish', 'quality', 'docker'], true)) {
                self::assertArrayNotHasKey('if', $job, $name);
            }
            foreach ($job['steps'] as $step) {
                self::assertArrayNotHasKey('continue-on-error', $step, $name);
                self::assertArrayNotHasKey('shell', $step, $name);
                $if = $step['if'] ?? null;
                if (null === $if || ('service' === $name && isset(self::CONDITIONS[$if]))) {
                    continue;
                }
                // Le reste ne contrôle rien : garder les journaux d'un échec, et se déconnecter.
                self::assertTrue(('failure()' === $if && str_starts_with($step['uses'] ?? '', 'actions/upload-artifact@'))
                    || ('always()' === $if && 'docker logout ghcr.io' === $step['run']), "$name : $if");
            }
        }
    }

    /**
     * Les étapes sont lancées avec de faux outils, qui notent leurs appels : une commande écrite sans être lancée ne compte
     * pas. Puis chaque appel échoue à son tour : son étape doit échouer.
     */
    public function testEveryServiceIsCheckedAndAFailureFailsItsStep(): void
    {
        $job = $this->jobs()['service'];
        self::assertFalse($job['strategy']['fail-fast']);
        self::assertSame(['nom' => ['orders', 'stock', 'payment', 'notification', 'bank', 'system-tests']], $job['strategy']['matrix']);

        foreach ($job['strategy']['matrix']['nom'] as $name) {
            $called = $this->callsOf($job['steps'], ['nom' => $name]);
            $expected = ['composer validate --strict', 'composer qualite', 'composer audit'];
            if ('system-tests' !== $name) {
                array_push($expected, 'composer test -- --coverage-clover', 'php /tests/verifier-couverture.php');
            }
            if (!\in_array($name, ['bank', 'system-tests'], true)) {
                $expected[] = 'composer mutation';
            }
            foreach ($expected as $control) {
                self::assertNotEmpty(preg_grep('#(^|\s)'.preg_quote($control, '#').'(\s|$)#', $called), "$name : « $control » n’est pas lancé.");
            }
            if ('system-tests' !== $name) {
                if (1 !== preg_match('#verifier-couverture\.php \S+ (\d+)$#m', implode("\n", $called), $threshold)) {
                    self::fail("$name : la couverture n’a pas de seuil.");
                }
                self::assertGreaterThanOrEqual(90, (int) $threshold[1]);
            }
        }
    }

    public function testEveryScriptIsRunWithinItsTimeLimit(): void
    {
        $job = $this->jobs()['essais'];
        self::assertFalse($job['strategy']['fail-fast']);
        self::assertSame(['images'], (array) $job['needs']);
        $rows = $job['strategy']['matrix']['include'];
        $scripts = array_map(static fn (string $script): string => basename($script, '.sh'), glob('/tests/verifier-*.sh') ?: []);
        self::assertGreaterThanOrEqual(8, \count($scripts));
        self::assertEqualsCanonicalizing([...$scripts, 'scanner-images'], array_column($rows, 'script'), 'Un script que la CI ne lance pas.');

        foreach ($rows as $row) {
            $called = $this->callsOf($job['steps'], $row, $limits);
            self::assertContains("tests/{$row['script']}.sh", $called);
            // Un script bloqué est arrêté puis tué avant la limite du job, qui effacerait son journal et son ménage.
            self::assertCount(1, $limits);
            if (1 !== preg_match('/^--kill-after=(\d+) (\d+)$/', $limits[0], $seconds)) {
                self::fail("Limite illisible : {$limits[0]}");
            }
            self::assertGreaterThan(60, (int) $seconds[1]);
            self::assertLessThanOrEqual(60 * $job['timeout-minutes'] - 240, (int) $seconds[1] + (int) $seconds[2]);
        }

        // Une seule construction, dans un seul job.
        $builds = array_filter($this->jobs(), static fn (array $job): bool => str_contains(serialize($job['steps']), 'construire-images.sh'));
        self::assertSame(['images'], array_keys($builds));
    }

    /**
     * Lance chaque étape, puis la relance en faisant échouer chacun de ses appels.
     *
     * @param list<array<string, mixed>> $steps
     * @param array<string, string>      $matrix
     * @param ?list<string>              $limits
     *
     * @param-out list<string>           $limits
     *
     * @return list<string> tous les appels
     */
    private function callsOf(array $steps, array $matrix, ?array &$limits = null): array
    {
        $called = [];
        $limits = [];
        foreach ($steps as $step) {
            if (!isset($step['run']) || (isset($step['if']) && !\in_array($matrix['nom'] ?? '', self::CONDITIONS[$step['if']] ?? [], true))) {
                continue;
            }
            $env = array_map(static fn (string $value): string => (string) preg_replace_callback(
                '/\$\{\{ ([\w.]+) \}\}/',
                static fn (array $found): string => str_starts_with($found[1], 'matrix.') ? $matrix[substr($found[1], 7)] ?? '' : self::identifiers('a'),
                $value,
            ), $step['env'] ?? []);
            [$code, $output, $calls, $times] = $this->runStep($step['run'], $env);
            self::assertSame(0, $code, $output);
            array_push($limits, ...$times);
            foreach ($calls as $call) {
                $called[] = $call;
                [$code] = $this->runStep($step['run'], $env, $call);
                self::assertNotSame(0, $code, "« $call » échoue, et son étape réussit.");
            }
        }

        return $called;
    }

    /**
     * Lance une étape où « bash », « docker », « timeout » et « ./service » ne font que noter leurs arguments. L'appel
     * $failing échoue.
     *
     * @param array<string, string> $env
     *
     * @return array{int, string, list<string>, list<string>} code, sortie, appels, limites de temps
     */
    private function runStep(string $script, array $env, string $failing = ''): array
    {
        $folder = sys_get_temp_dir().'/ci-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $fakes = <<<'BASH'
            noter() {
                # Le dossier change à chaque passage : un appel doit s'écrire pareil d'une fois à l'autre.
                local appel="${*//$RUNNER_TEMP/dossier}"
                printf '%s\n' "$appel" >> "$RUNNER_TEMP/appels"
                [[ "$appel" != "$FAILING" ]] || return 1
                [[ "$*" != tests/identifier-images.sh ]] || echo "$CONSTRUITES"
            }
            bash() { noter "$@"; }
            docker() { noter "$@"; }
            git() { printf '%s\trefs/heads/main\n' "$HEAD"; }
            # Le vrai « timeout » lancerait le vrai bash.
            timeout() {
                local limite=()
                while [[ "$1" == -* ]]; do limite+=("$1"); shift; done
                printf '%s\n' "${limite[*]} $1" >> "$RUNNER_TEMP/limites"
                shift
                "$@"
            }
            export -f noter

            BASH;
        file_put_contents("$folder/service", "#!/usr/bin/env bash\nnoter \"\$@\"\n");
        chmod("$folder/service", 0o755);
        $process = new Process(['bash', '-eo', 'pipefail', '-c', $fakes.$script], $folder, $env + [
            'RUNNER_TEMP' => $folder,
            'FAILING' => $failing,
            'GITHUB_OUTPUT' => $folder.'/sorties',
            'GITHUB_SHA' => str_repeat('c', 40),
            'GITHUB_SERVER_URL' => 'https://github.example',
            'GITHUB_REPOSITORY' => 'essai/depot',
            'CONSTRUITES' => self::identifiers('a'),
        ]);
        $lines = static fn (string $file): array => is_file("$folder/$file") ? array_values(array_filter(explode("\n", (string) file_get_contents("$folder/$file")))) : [];
        try {
            $code = $process->run();

            return [$code, $process->getOutput().$process->getErrorOutput(), $lines('appels'), $lines('limites')];
        } finally {
            array_map(unlink(...), glob($folder.'/*') ?: []);
            rmdir($folder);
        }
    }

    /**
     * Joue toutes les étapes de « publish » avec de faux outils.
     *
     * @return ?list<string> les étiquettes envoyées, chacune pour les cinq images ; null si le job échoue sans rien envoyer
     */
    private function tagsSentBy(string $type, string $ref, string $head): ?array
    {
        $sent = [];
        foreach ($this->jobs()['publish']['steps'] as $step) {
            if (!isset($step['run'])) {
                continue;
            }
            [$code, $output, $calls] = $this->runStep($step['run'], [
                'GITHUB_REF_TYPE' => $type, 'GITHUB_REF_NAME' => $ref, 'GITHUB_ACTOR' => 'essai', 'GITHUB_TOKEN' => 'essai',
                'PREFIXE' => $this->jobs()['publish']['env']['PREFIXE'], 'HEAD' => $head,
            ]);
            foreach ($calls as $call) {
                if (str_starts_with($call, 'tests/envoyer-image.sh ')) {
                    $sent[] = substr($call, \strlen('tests/envoyer-image.sh '));
                }
            }
            if (0 !== $code) {
                self::assertSame([], $sent, "Des images sont parties avant l’échec : $output");

                return null;
            }
        }

        $tags = array_values(array_unique(array_map(static fn (string $image): string => explode(':', $image)[1], $sent)));
        $expected = [];
        foreach ($tags as $tag) {
            foreach (['orders', 'stock', 'payment', 'notification', 'bank'] as $name) {
                $expected[] = "ghcr.io/baptistedev-fullstack/symfony-senior-nv4-$name:$tag";
            }
        }
        self::assertSame($expected, $sent);

        return $tags;
    }

    /** Lance l'étape avec un faux Docker, dont les images chargées ont les identifiants $loaded. */
    private function check(string $script, string $built, string $loaded): int
    {
        return $this->runScript("docker() { :; }\nbash() { echo \"\$CHARGEES\"; }\n".$script, [
            'CONSTRUITES' => $built,
            'CHARGEES' => $loaded,
            'RUNNER_TEMP' => '/inexistant',
        ]);
    }

    /** @param array<string, string> $env */
    private function runScript(string $script, array $env): int
    {
        return new Process(['bash', '-eo', 'pipefail', '-c', $script], env: $env)->run();
    }

    private static function identifiers(string $digit): string
    {
        return implode(' ', array_map(static fn (string $name): string => "$name=sha256:".str_repeat($digit, 64), ['orders', 'stock', 'payment', 'notification', 'bank', 'dev']));
    }

    /** @return array<string, mixed> */
    private function workflow(): array
    {
        return Yaml::parse($this->read('/.github/workflows/ci.yml'));
    }

    /** @return array<string, array<string, mixed>> */
    private function jobs(): array
    {
        return $this->workflow()['jobs'];
    }

    private function read(string $path): string
    {
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
