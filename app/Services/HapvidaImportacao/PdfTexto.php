<?php

namespace App\Services\HapvidaImportacao;

use RuntimeException;

/**
 * Extrai o texto de um PDF com `pdftotext -table -enc UTF-8` (Xpdf/poppler) e
 * devolve as páginas separadas (o pdftotext separa páginas com \f).
 *
 * O modo -table mantém cada linha da tabela inteira e alinhada por colunas,
 * que é o que o PaginaParser precisa. O caminho do executável vem de
 * HAPVIDA_PDFTOTEXT no .env; no PC do Richard é o pdftotext do Git for Windows.
 */
final class PdfTexto
{
    public const PADRAO_WINDOWS = 'C:\\Program Files\\Git\\mingw64\\bin\\pdftotext.exe';

    public function __construct(private readonly ?string $binario = null) {}

    public function binario(): string
    {
        $bin = $this->binario ?? env('HAPVIDA_PDFTOTEXT') ?: null;
        if ($bin === null) {
            $bin = is_file(self::PADRAO_WINDOWS) ? self::PADRAO_WINDOWS : 'pdftotext';
        }

        return $bin;
    }

    public function disponivel(): bool
    {
        $bin = $this->binario();
        if (is_file($bin)) {
            return true;
        }
        $saida = @shell_exec((PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ') . escapeshellarg($bin) . ' 2>&1');

        return is_string($saida) && trim($saida) !== '' && !str_contains($saida, 'INFO:');
    }

    /** @return string[] páginas (texto UTF-8, sem \r) */
    public function paginas(string $caminhoPdf): array
    {
        if (!is_file($caminhoPdf)) {
            throw new RuntimeException("Arquivo não encontrado: {$caminhoPdf}");
        }
        $cmd = escapeshellarg($this->binario()) . ' -table -enc UTF-8 ' . escapeshellarg($caminhoPdf) . ' -';
        $descr = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descr, $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Não foi possível executar o pdftotext (' . $this->binario() . ').');
        }
        $texto = stream_get_contents($pipes[1]);
        $erro = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $codigo = proc_close($proc);
        if ($codigo !== 0 || $texto === false || trim((string) $texto) === '') {
            throw new RuntimeException('pdftotext falhou (código ' . $codigo . '): ' . trim((string) $erro));
        }

        return self::separarPaginas((string) $texto);
    }

    /** @return string[] */
    public static function separarPaginas(string $texto): array
    {
        $texto = str_replace("\r\n", "\n", $texto);
        $paginas = explode("\f", $texto);
        // o pdftotext termina cada página com \f, então sobra uma página vazia no fim
        while ($paginas && trim(end($paginas)) === '') {
            array_pop($paginas);
        }

        return $paginas;
    }
}
