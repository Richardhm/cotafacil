<?php

namespace App\Services\HapvidaImportacao;

/**
 * Utilitários de texto para a leitura das tabelas Hapvida extraídas com
 * `pdftotext -table`. Toda a análise é feita sobre uma versão ASCII/maiúscula
 * da linha em que cada caractere original vira exatamente um caractere, para
 * que a posição (coluna) de cada token continue valendo como coordenada X.
 */
final class Texto
{
    private const ACENTOS = [
        'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'ñ' => 'n',
        'Á' => 'A', 'À' => 'A', 'Ã' => 'A', 'Â' => 'A', 'Ä' => 'A',
        'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
        'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'Ó' => 'O', 'Ò' => 'O', 'Õ' => 'O', 'Ô' => 'O', 'Ö' => 'O',
        'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'Ç' => 'C', 'Ñ' => 'N',
        '¹' => '1', '²' => '2', '³' => '3', 'º' => 'o', 'ª' => 'a',
        '–' => '-', '—' => '-', '“' => '"', '”' => '"', '’' => "'", '‘' => "'",
    ];

    /** Converte para ASCII mantendo 1 caractere por caractere (posições preservadas). */
    public static function ascii(string $s): string
    {
        $s = strtr($s, self::ACENTOS);
        // qualquer outro caractere fora do ASCII imprimível vira "?" (1 caractere)
        return (string) preg_replace('/[^\x20-\x7E\t]/u', '?', $s);
    }

    /** ASCII + maiúsculas, posições preservadas. */
    public static function normalizar(string $s): string
    {
        return strtoupper(self::ascii($s));
    }

    /** Normaliza e colapsa espaços (para comparações, não para posições). */
    public static function chave(string $s): string
    {
        return trim((string) preg_replace('/\s+/', ' ', self::normalizar($s)));
    }

    /**
     * Remove todos os espaços da linha normalizada e devolve também o mapa
     * posição-sem-espaço => posição original, para localizar tokens cujo texto
     * saiu quebrado ("NOSSO  P   LANO", "C OM COP ARTICIPACAO").
     *
     * @return array{0:string,1:int[]}
     */
    public static function semEspacos(string $linhaNorm): array
    {
        $out = '';
        $mapa = [];
        $len = strlen($linhaNorm);
        for ($i = 0; $i < $len; $i++) {
            $c = $linhaNorm[$i];
            if ($c === ' ' || $c === "\t") {
                continue;
            }
            $mapa[strlen($out)] = $i;
            $out .= $c;
        }

        return [$out, $mapa];
    }

    /**
     * Procura tokens (regex sobre a versão sem espaços) e devolve cada um com
     * o texto casado e as colunas inicial/final na linha original.
     *
     * @return array<int, array{tok:string, ini:int, fim:int, x:float}>
     */
    public static function tokens(string $linhaNorm, string $regexSemEspacos): array
    {
        [$str, $mapa] = self::semEspacos($linhaNorm);
        if ($str === '' || !preg_match_all($regexSemEspacos, $str, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $tokens = [];
        foreach ($m[0] as [$texto, $offset]) {
            $ini = $mapa[$offset];
            $fim = $mapa[$offset + strlen($texto) - 1];
            $tokens[] = ['tok' => $texto, 'ini' => $ini, 'fim' => $fim, 'x' => ($ini + $fim) / 2];
        }

        return $tokens;
    }

    /** "1.234,56" => 1234.56 */
    public static function dinheiro(string $s): float
    {
        $s = preg_replace('/[^0-9,.\-]/', '', $s); // tolera "R$ 1.234,56"

        return (float) str_replace(',', '.', str_replace('.', '', (string) $s));
    }

    /** 1234.5 => "1.234,50" */
    public static function moeda(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }
}
