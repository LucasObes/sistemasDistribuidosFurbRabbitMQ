<?php

declare(strict_types=1);

namespace app\services;

/**
 * Grade semanal da tela de matrícula: colunas de segunda a sexta e quatro faixas de
 * uma hora, das 18:00 às 22:00. Uma turma ocupa todas as faixas que o horário dela
 * toca; turmas que se sobrepõem no mesmo dia ficam lado a lado, em raias.
 */
final class WeekScheduleService
{
    public const DAYS = [
        'Monday' => 'Segunda',
        'Tuesday' => 'Terça',
        'Wednesday' => 'Quarta',
        'Thursday' => 'Quinta',
        'Friday' => 'Sexta'
    ];

    public const FIRST_HOUR = 18;
    public const LAST_HOUR = 22;

    /** @return list<array{start: string, end: string}> */
    public static function slots(): array
    {
        $slots = [];

        for ($hour = self::FIRST_HOUR; $hour < self::LAST_HOUR; $hour++) {
            $slots[] = [
                'start' => sprintf('%02d:00', $hour),
                'end' => sprintf('%02d:00', $hour + 1)
            ];
        }

        return $slots;
    }

    /** "19:30" vira 1170; qualquer outra coisa vira null. */
    public static function minutes(mixed $time): ?int
    {
        if (!is_string($time) || !preg_match('/^(\d{2}):(\d{2})$/D', $time, $parts)) {
            return null;
        }

        return (int) $parts[1] * 60 + (int) $parts[2];
    }

    /**
     * @param array<string, array<string, mixed>> $catalog turmas do CatalogService
     * @return array{
     *     columns: array<string, array{label: string, lanes: int,
     *         items: list<array{key: string, rowStart: int, rowEnd: int, lane: int}>}>,
     *     outside: list<string>
     * }
     */
    public static function build(array $catalog): array
    {
        $columns = [];

        foreach (self::DAYS as $day => $label) {
            $columns[$day] = ['label' => $label, 'lanes' => 1, 'items' => []];
        }

        $outside = [];
        $first = self::FIRST_HOUR * 60;

        foreach ($catalog as $key => $course) {
            $day = $course['diaSemana'] ?? null;
            $start = self::minutes($course['inicio'] ?? null);
            $end = self::minutes($course['fim'] ?? null);

            if (
                !isset($columns[$day]) || $start === null || $end === null || $start >= $end
                || $start < $first || $end > self::LAST_HOUR * 60
            ) {
                $outside[] = (string) $key;
                continue;
            }

            $columns[$day]['items'][] = [
                'key' => (string) $key,
                'rowStart' => intdiv($start - $first, 60) + 1,
                'rowEnd' => intdiv($end - $first + 59, 60) + 1,
                'lane' => 1
            ];
        }

        foreach ($columns as &$column) {
            usort(
                $column['items'],
                static fn(array $a, array $b): int => [$a['rowStart'], $b['rowEnd']] <=> [$b['rowStart'], $a['rowEnd']]
            );
            // Cada raia guarda a linha em que fica livre; a turma vai para a primeira raia livre.
            $laneEnds = [];

            foreach ($column['items'] as &$item) {
                $lane = 0;

                while (isset($laneEnds[$lane]) && $laneEnds[$lane] > $item['rowStart']) {
                    ++$lane;
                }

                $laneEnds[$lane] = $item['rowEnd'];
                $item['lane'] = $lane + 1;
            }

            unset($item);
            $column['lanes'] = max(1, count($laneEnds));
        }

        unset($column);

        return ['columns' => $columns, 'outside' => $outside];
    }

    /**
     * Mesma regra do Serviço Acadêmico: mesmo dia e intervalos que se cruzam. Uma aula
     * que termina às 20:00 não choca com outra que começa às 20:00. Sem horário, não há
     * como afirmar choque.
     */
    public static function conflicts(array $a, array $b): bool
    {
        $startA = self::minutes($a['inicio'] ?? null);
        $endA = self::minutes($a['fim'] ?? null);
        $startB = self::minutes($b['inicio'] ?? null);
        $endB = self::minutes($b['fim'] ?? null);

        if ($startA === null || $endA === null || $startB === null || $endB === null) {
            return false;
        }

        return ($a['diaSemana'] ?? '') !== ''
        && ($a['diaSemana'] ?? '') === ($b['diaSemana'] ?? '')
        && $startA < $endB
        && $startB < $endA;
    }
}
