<?php

namespace Mupy\ProvetApi\Facades;

use Illuminate\Support\Facades\Facade;
use Mupy\ProvetApi\ProvetClient;

/**
 * @method static \Mupy\ProvetApi\Connection connection(?string $name = null)
 * @method static object get(\Mupy\ProvetApi\Paths\Path $path)
 * @method static object getUrl(string $url)
 * @method static int count(\Mupy\ProvetApi\Paths\Path $path)
 * @method static object post(\Mupy\ProvetApi\Paths\Path $path, array $data = [])
 * @method static object put(\Mupy\ProvetApi\Paths\Path $path, array $data = [])
 * @method static object patch(\Mupy\ProvetApi\Paths\Path $path, array $data = [])
 * @method static bool delete(\Mupy\ProvetApi\Paths\Path $path)
 * @method static \Mupy\ProvetApi\Paginator paginate(\Mupy\ProvetApi\Paths\Path $path)
 *
 * @see ProvetClient
 */
class Provet extends Facade
{
    protected static function getFacadeAccessor()
    {
        return 'provet';
    }
}
