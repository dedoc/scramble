<?php

namespace Dedoc\Scramble\Tests\Support\TypeToSchemaExtensions\Files;

class PlainObjectNativeBooleanLiterals
{
    public true $ok = true;

    public false $no = false;

    public string|false $maybe = 'x';
}
