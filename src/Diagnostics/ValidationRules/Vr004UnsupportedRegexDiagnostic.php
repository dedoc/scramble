<?php

namespace Dedoc\Scramble\Diagnostics\ValidationRules;

use Dedoc\Scramble\Diagnostics\AbstractDiagnostic;
use Dedoc\Scramble\Diagnostics\DiagnosticSeverity;

class Vr004UnsupportedRegexDiagnostic extends AbstractDiagnostic
{
    private string $field;

    private string $regex;

    public static function forRegex(string $field, string $regex): self
    {
        $diagnostic = new self(
            DiagnosticSeverity::Warning,
            'Cannot document `regex` rule of `'.$field.'` as a JSON Schema pattern',
            tip: 'The expression `'.$regex.'` uses PCRE features that ECMA-262 does not support, so the `pattern` keyword is omitted.',
        );
        $diagnostic->field = $field;
        $diagnostic->regex = $regex;

        return $diagnostic;
    }

    public function code(): string
    {
        return 'VR004';
    }

    public function key(): string
    {
        return parent::key().'|'.$this->field.'|'.$this->regex;
    }
}
