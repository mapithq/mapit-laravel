<?php

namespace Mapit\Output;

use Mapit\Impact\ImpactRules;

/**
 * Builds the viewer as one self-contained HTML file: the sources in
 * resources/viewer/ and the graph are inlined, so it works offline from file://.
 */
final class HtmlWriter
{
    private const ASSETS = __DIR__.'/../../resources/viewer';

    /**
     * @param  string  $graphJson  the output of JsonWriter::encode()
     * @param  string  $appRoot  absolute path of the scanned app, used only for "open in editor" links
     */
    public function write(string $graphJson, string $path, string $appRoot): void
    {
        AtomicFile::write($path, $this->render($graphJson, $appRoot));
    }

    public function render(string $graphJson, string $appRoot): string
    {
        $context = json_encode(['root' => $appRoot, 'impact' => ImpactRules::toArray()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // strtr replaces in one pass: placeholder-like text inside the graph stays as it is.
        return strtr($this->asset('template.html'), [
            '/*@@STYLE@@*/' => $this->asset('viewer.css'),
            '/*@@CYTOSCAPE@@*/' => $this->asset('vendor/cytoscape.min.js'),
            '/*@@APP@@*/' => $this->asset('layout.js').$this->asset('viewer.js'),
            '/*@@GRAPH@@*/' => $this->scriptSafe($graphJson),
            '/*@@CONTEXT@@*/' => $this->scriptSafe($context),
        ]);
    }

    /** `<` only occurs inside JSON strings, where its unicode escape means the same and cannot close the script tag. */
    private function scriptSafe(string $json): string
    {
        return str_replace('<', '\u003c', $json);
    }

    private function asset(string $name): string
    {
        $contents = file_get_contents(self::ASSETS.'/'.$name);
        if ($contents === false) {
            throw new \RuntimeException("Missing viewer asset {$name}.");
        }

        return $contents;
    }
}
