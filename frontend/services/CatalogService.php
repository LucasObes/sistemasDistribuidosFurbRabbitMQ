<?php

declare(strict_types=1);

namespace app\services;

use InvalidArgumentException;
use JsonException;
use Predis\ClientInterface;
use RuntimeException;
use Throwable;
use Yii;

/**
 * Catálogo do semestre, buscado no Serviço Acadêmico e formatado para as telas.
 *
 * O Serviço Acadêmico é o dono do catálogo. O portal guarda só a última resposta da
 * API, para continuar aceitando solicitações com o serviço fora do ar (desacoplamento
 * temporal): a mensagem fica na fila e as regras são aplicadas quando ele voltar.
 */
final class CatalogService
{
    private const DAYS = [
        'Sunday' => 'Domingo',
        'Monday' => 'Segunda-feira',
        'Tuesday' => 'Terça-feira',
        'Wednesday' => 'Quarta-feira',
        'Thursday' => 'Quinta-feira',
        'Friday' => 'Sexta-feira',
        'Saturday' => 'Sábado'
    ];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $loaded = [];

    /** @var array<string, bool> */
    private array $stale = [];

    public function __construct(
        private AcademicApiService $api,
        private ClientInterface $redis,
        private string $prefix = 'portal:'
    ) {
    }

    /**
     * Turmas indexadas por "CODIGO:TURMA", o valor enviado pelo formulário.
     *
     * @return array<string, array{codigo: string, turma: string, nome: string, dia: string, horario: string,
     *     diaSemana: string, inicio: string, fim: string, creditos: int, area: string, vagas: int,
     *     ocupadas: int, disponiveis: int, preRequisitos: list<string>}>
     * @throws RuntimeException quando a API está fora do ar e não há cópia anterior
     */
    public function all(string $semester): array
    {
        if (isset($this->loaded[$semester])) {
            return $this->loaded[$semester];
        }

        $catalog = [];

        foreach ($this->fetch($semester) as $item) {
            if (!is_array($item) || !is_string($item['disciplina'] ?? null) || !is_string($item['turma'] ?? null)) {
                continue;
            }

            $start = is_string($item['horaInicio'] ?? null) ? $item['horaInicio'] : '';
            $end = is_string($item['horaFim'] ?? null) ? $item['horaFim'] : '';
            $day = is_string($item['diaSemana'] ?? null) ? $item['diaSemana'] : '';
            $catalog[$item['disciplina'] . ':' . $item['turma']] = [
                'codigo' => $item['disciplina'],
                'turma' => $item['turma'],
                'nome' => (string) ($item['nome'] ?? $item['disciplina']),
                'dia' => self::DAYS[$day] ?? 'A definir',
                'horario' => $start !== '' && $end !== '' ? $start . ' – ' . $end : '',
                'diaSemana' => $day,
                'inicio' => $start,
                'fim' => $end,
                'creditos' => (int) ($item['creditos'] ?? 0),
                'area' => (string) ($item['area'] ?? ''),
                'vagas' => (int) ($item['vagas'] ?? 0),
                'ocupadas' => (int) ($item['ocupadas'] ?? 0),
                'disponiveis' => (int) ($item['vagasDisponiveis'] ?? 0),
                'preRequisitos' => array_values(array_filter((array) ($item['preRequisitos'] ?? []), 'is_string'))
            ];
        }

        return $this->loaded[$semester] = $catalog;
    }

    /** Verdadeiro quando all() usou a última cópia porque a API não respondeu. */
    public function isStale(string $semester): bool
    {
        return $this->stale[$semester] ?? false;
    }

    private function fetch(string $semester): array
    {
        $key = $this->prefix . 'catalogo:' . $semester;

        try {
            $items = $this->api->turmas($semester);
        } catch (RuntimeException $error) {
            $copy = $this->redis->get($key);

            if (!is_string($copy)) {
                throw $error;
            }

            Yii::warning($error->getMessage() . ' Usando a última cópia do catálogo.', __METHOD__);
            $this->stale[$semester] = true;

            try {
                return json_decode($copy, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw $error;
            }
        }

        try {
            $this->redis->set($key, json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } catch (Throwable $error) {
            // A cópia é só contingência: falhar ao gravá-la não impede a tela.
            Yii::warning('Cópia do catálogo não gravada: ' . $error->getMessage(), __METHOD__);
        }

        return $items;
    }

    /** @return list<string> */
    public static function areas(array $catalog): array
    {
        $areas = array_values(array_unique(array_filter(array_column($catalog, 'area'))));

        sort($areas);

        return $areas;
    }

    public function select(array $keys, string $semester): array
    {
        $catalog = $this->all($semester);

        if (!array_is_list($keys) || count($keys) < 1 || count($keys) > count($catalog)) {
            throw new InvalidArgumentException('Selecione ao menos uma disciplina, sem repetições.');
        }

        $selected = [];

        foreach ($keys as $key) {
            if (!is_string($key) || !isset($catalog[$key])) {
                throw new InvalidArgumentException('Uma das turmas selecionadas não está no catálogo.');
            }

            $selected[] = $catalog[$key];
        }

        if (count(array_unique($keys)) !== count($keys)) {
            throw new InvalidArgumentException('Selecione cada disciplina apenas uma vez.');
        }

        // A tela já bloqueia essas combinações; aqui vale para quem envia o formulário à mão.
        foreach ($selected as $index => $course) {
            foreach (array_slice($selected, $index + 1) as $other) {
                if ($course['codigo'] === $other['codigo']) {
                    throw new InvalidArgumentException(
                        'Escolha apenas uma turma de ' . $course['nome'] . '.'
                    );
                }

                if (WeekScheduleService::conflicts($course, $other)) {
                    throw new InvalidArgumentException(
                        'Conflito de horário entre ' . $course['nome'] . ' e ' . $other['nome'] . '.'
                    );
                }
            }
        }

        return $selected;
    }
}
