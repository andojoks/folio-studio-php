<?php

declare(strict_types=1);

namespace Folio\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Folio\Folio make(array $options = [])
 * @method static \Folio\Folio fromSVG(string $svg, array|object|null $data = null, array $options = [])
 * @method static \Folio\Folio fromTemplate(string $name, array $data = [], array $options = [])
 * @method static \Folio\Folio fromSpec(array $project, mixed $data = [], array $options = [])
 * @method static array{doc:\Folio\Folio,measured:array<string,array{w:float,h:float}>} buildSpec(array $project, mixed $data = [], array $options = [])
 * @method static \Folio\Folio fromBlade(string $view, array $data = [], array $options = [], ?callable $renderer = null)
 * @method static list<array{name:string,title:string}> templates()
 * @method static array<string,mixed> template(string $name)
 * @method static void registerTemplate(string $name, array $def)
 * @method static array<string,mixed> getConfig()
 */
class Folio extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'folio';
    }
}
