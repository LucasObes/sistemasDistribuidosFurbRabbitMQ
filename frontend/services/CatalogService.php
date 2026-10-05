<?php

declare(strict_types=1);

namespace app\services;

use InvalidArgumentException;

final class CatalogService
{
    public static function all(): array
    {
        return [
            'CCP0031:A' => [
                'codigo' => 'CCP0031',
                'turma' => 'A',
                'nome' => 'Sistemas Distribuídos',
                'dia' => 'Segunda-feira',
                'horario' => '18:30 – 22:00',
                'creditos' => 4,
                'vagas' => 24,
                'area' => 'Computação'
            ],
            'MAT0045:B' => [
                'codigo' => 'MAT0045',
                'turma' => 'B',
                'nome' => 'Matemática Discreta',
                'dia' => 'Terça-feira',
                'horario' => '18:30 – 22:00',
                'creditos' => 4,
                'vagas' => 18,
                'area' => 'Matemática'
            ],
            'CCP0028:A' => [
                'codigo' => 'CCP0028',
                'turma' => 'A',
                'nome' => 'Banco de Dados II',
                'dia' => 'Quarta-feira',
                'horario' => '18:30 – 22:00',
                'creditos' => 4,
                'vagas' => 12,
                'area' => 'Computação'
            ],
            'CCP0040:A' => [
                'codigo' => 'CCP0040',
                'turma' => 'A',
                'nome' => 'Engenharia de Software',
                'dia' => 'Quinta-feira',
                'horario' => '18:30 – 22:00',
                'creditos' => 4,
                'vagas' => 30,
                'area' => 'Computação'
            ],
            'CCP0035:B' => [
                'codigo' => 'CCP0035',
                'turma' => 'B',
                'nome' => 'Redes de Computadores',
                'dia' => 'Sexta-feira',
                'horario' => '18:30 – 22:00',
                'creditos' => 4,
                'vagas' => 16,
                'area' => 'Computação'
            ],
            'HUM0012:A' => [
                'codigo' => 'HUM0012',
                'turma' => 'A',
                'nome' => 'Ética e Cidadania',
                'dia' => 'Sábado',
                'horario' => '08:00 – 09:40',
                'creditos' => 2,
                'vagas' => 40,
                'area' => 'Formação geral'
            ],
        ];
    }

    public static function select(array $keys): array
    {
        if (!array_is_list($keys) || count($keys) < 1 || count($keys) > count(self::all())) {
            throw new InvalidArgumentException('Selecione de uma a seis disciplinas, sem repetições.');
        }

        $catalog = self::all();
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

        return $selected;
    }
}
