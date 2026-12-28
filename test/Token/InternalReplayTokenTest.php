<?php declare(strict_types=1);

namespace Base3\Core\Test\Token;

use PHPUnit\Framework\TestCase;

final class InternalReplayTokenTest extends TestCase {

	public function testIndependentProcessesCanClaimTheSameNonceOnlyOnce(): void {
		if (!function_exists('proc_open')) self::markTestSkipped('Process creation is unavailable.');
		$root=dirname(__DIR__,4);
		$dir=sys_get_temp_dir().'/base3-replay-'.bin2hex(random_bytes(12));
		self::assertTrue(mkdir($dir.'/FileToken',0700,true));
		$code=<<<'CODE'
define('Base3\\Core\\Token\\FileToken\\DIR_LOCAL',$argv[2]);
require $argv[1].'/plugin/CoreFoundation/src/Api/ICheck.php';
require $argv[1].'/plugin/CoreFoundation/src/Token/Api/IToken.php';
require $argv[1].'/plugin/CoreFoundation/src/Token/Api/IReplayTokenStore.php';
require $argv[1].'/plugin/Core/src/Token/FileToken/FileToken.php';
$store=new Base3\Core\Token\FileToken\FileToken();
echo $store->claim('internalhmacauth','internal',str_repeat('a',32),601)?'1':'0';
CODE;
		$processes=[];
		try {
			for($i=0;$i<6;$i++) {
				$proc=proc_open([PHP_BINARY,'-r',$code,$root,$dir],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
				self::assertIsResource($proc);
				fclose($pipes[0]);
				$processes[]=[$proc,$pipes];
			}
			$results=[];
			foreach($processes as &$item) {
				[$proc,$pipes]=$item;
				$results[]=stream_get_contents($pipes[1]);
				$error=stream_get_contents($pipes[2]);
				fclose($pipes[1]); fclose($pipes[2]);
				$exit=proc_close($proc);
				$item=null;
				self::assertSame(0,$exit,$error);
				self::assertSame('',$error);
			}
			unset($item);
			sort($results);
			self::assertSame(['0','0','0','0','0','1'],$results);
		} finally {
			foreach($processes as $item) {
				if($item===null) continue;
				[$proc,$pipes]=$item;
				foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
				if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}
			}
			foreach(glob($dir.'/FileToken/*')?:[] as $path) unlink($path);
			rmdir($dir.'/FileToken');rmdir($dir);
		}
	}
}
