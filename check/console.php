<?php // console of the test kernel of core or user, with a folder for the migrations that "diff" writes
require getcwd().'/vendor/autoload.php';
$file = getcwd().(getenv('REPO') === 'user' ? '/tests/integration/IbexaTestKernel.php' : '/tests/integration/Core/TestKernel.php');
$source = file_get_contents($file);
$open = sys_get_temp_dir().'/kernel-'.md5($file).'.php'; // the kernel class without "final", so that it can be extended
file_put_contents($open, str_replace('__DIR__', var_export(dirname($file), true), preg_replace('/^final class /m', 'class ', $source)));
require $open;
class_alias(getenv('REPO') === 'user' ? 'Ibexa\Tests\Integration\User\IbexaTestKernel' : 'Ibexa\Tests\Integration\Core\TestKernel', 'BaseKernelOfTheCheck');
class KernelOfTheCheck extends BaseKernelOfTheCheck
{
    public function registerContainerConfiguration(Symfony\Component\Config\Loader\LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $dir = getcwd().'/written-migrations';
        is_dir($dir) || mkdir($dir);
        $loader->load(static function (Symfony\Component\DependencyInjection\ContainerBuilder $c) use ($dir): void {
            $c->loadFromExtension('doctrine_migrations', ['migrations_paths' => ['CheckMigrations' => $dir]]);
        });
    }
}
(new Symfony\Bundle\FrameworkBundle\Console\Application(new KernelOfTheCheck('test', false)))->run();
