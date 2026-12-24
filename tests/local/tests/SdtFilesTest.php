<?php

/**
 * Database tests for Structured Document Text (SDT) selection, registration, and extraction
 * admission and authorized delivery. Uses simulated AWS responses to guard version reuse,
 * source binding and failure recovery without contacting cloud services.
 */

require_once 'include/bootstrap.inc.php';
require_once __DIR__ . '/../../../model/Error.inc.php';

class SdtFilesTest extends \PHPUnit\Framework\TestCase {
	private $libraryID, $userID, $shardID, $itemID, $fileID, $sourceHash, $originalAWS, $original = [];
	private $mock;
	private const PDF = ['packVersion'=>1,'schemaVersion'=>'1.2.0','processorType'=>1,'processorVersion'=>15];
	private $originalAvailable = true;

	public function setUp(): void {
		require 'include/config.inc.php';
		$this->shardID = Zotero_Shards::getByLibraryID(Zotero_Users::getLibraryIDFromUserID($config['userID']));
		foreach (['S3_BUCKET_SDT','READ_ONLY'] as $name) $this->original[$name] = Z_CONFIG::$$name;
		Z_CONFIG::$S3_BUCKET_SDT = 'sdt-test';
		$this->libraryID = Zotero_Libraries::add('user', $this->shardID);
		$this->userID = 1000000000 + $this->libraryID;
		Zotero_DB::query('INSERT INTO users (userID,libraryID,username) VALUES (?,?,?)',
			[$this->userID, $this->libraryID, 'sdt-test-' . $this->libraryID]);
		$this->itemID = Zotero_ID::get('items');
		Zotero_DB::query('INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) '
			. "VALUES (?,?,14,'ABCD2345',0,NOW(),NOW(),NOW())", [$this->itemID, $this->libraryID], $this->shardID);
		$bytes = 'controlled PDF source ' . $this->libraryID;
		$md5 = md5($bytes);
		$this->sourceHash = $md5;
		Zotero_DB::query("INSERT INTO storageFiles (hash,filename,size,zip) VALUES (?,'sdt-test.pdf',?,0)", [$md5, strlen($bytes)]);
		$this->fileID = Zotero_DB::valueQuery("SELECT storageFileID FROM storageFiles WHERE hash=? AND filename='sdt-test.pdf' AND zip=0", $md5);
		Zotero_DB::query("INSERT INTO itemAttachments (itemID,linkMode,mimeType,storageHash,path) VALUES (?,'IMPORTED_FILE','application/pdf',?,'storage:sdt-test.pdf')", [$this->itemID, $md5], $this->shardID);
		Zotero_DB::query('INSERT INTO storageFileItems (storageFileID,itemID,mtime,size) VALUES (?,?,0,?)', [$this->fileID, $this->itemID, strlen($bytes)], $this->shardID);
		$this->originalAWS = Z_Core::$AWS;
		$this->mock = new \Aws\MockHandler();
		setTestAWSSDK(new \Aws\Sdk(['region' => 'us-east-1', 'version' => 'latest',
			'credentials' => ['key' => 'test', 'secret' => 'test'], 'handler' => function ($command,$request) {
				if ($this->originalAvailable && $command->getName()==='HeadObject' && $command['Key']===$this->sourceHash) return \GuzzleHttp\Promise\Create::promiseFor(new \Aws\Result([]));
				return ($this->mock)($command,$request);
			}]));
	}

	public function tearDown(): void {
		setTestAWSSDK($this->originalAWS);
		foreach ($this->original as $name => $value) Z_CONFIG::$$name = $value;
		Zotero_DB::rollback(true);
		Zotero_DB::query('DELETE FROM sdtFiles WHERE sourceHash=?', $this->sourceHash);
		Zotero_Items::unload($this->itemID);
		Zotero_DB::query('DELETE FROM users WHERE userID=? AND libraryID=?', [$this->userID, $this->libraryID]);
		Zotero_DB::query('DELETE FROM settings WHERE libraryID=?', $this->libraryID, $this->shardID);
		Zotero_DB::query('DELETE FROM shardLibraries WHERE libraryID=?', $this->libraryID, $this->shardID);
		Zotero_DB::query('DELETE FROM libraries WHERE libraryID=?', $this->libraryID);
		Zotero_DB::query('DELETE FROM storageFiles WHERE storageFileID=?', $this->fileID);
	}

	private function request() {
		return (object) ['libraryID' => $this->libraryID, 'itemKey' => 'ABCD2345',
			'md5' => $this->sourceHash];
	}

	private function candidate() {
		return (object) (['sourceHash'=>$this->sourceHash] + self::PDF);
	}
	// Supplies the trusted stored size while exercising real SQL registration without S3.
	private function register($b,$bytes=14) {
		if (!isset($b->failureCode)) $b=(object) ((array)$b + ['bytes'=>$bytes]);
		return Zotero_SdtFiles::register($b);
	}
	private function records() {
		return Zotero_SdtFiles::lookup($this->request())['records'];
	}
	// Repeating the request can coalesce. Replacing the file must enqueue new work.
	public function testInteractiveAdmissionUsesStableSourceGroupingAndRejectsSharedQueues() {
		$queue = Z_CONFIG::$SDT_QUEUE_URL;
		Z_CONFIG::$SDT_QUEUE_URL = 'https://sqs.us-east-1.amazonaws.com/123456789012/interactive.fifo';
		$background = setTestGenerationQueues();

		try {
			$ids = [];
			foreach ([$this->sourceHash,$this->sourceHash,str_repeat('f',32)] as $md5) {
				$this->mock->append(new \Aws\Result(['MessageId'=>'confirmed']));
				Zotero_SdtFiles::requestSDT($this->libraryID,'ABCD2345',$md5);
				$command = $this->mock->getLastCommand();
				$ids[] = $command['MessageDeduplicationId'];
				$this->assertSame('sdt:'.$md5,$command['MessageGroupId']);
				$this->assertSame(['libraryID'=>$this->libraryID,'itemKey'=>'ABCD2345','md5'=>$md5],json_decode($command['MessageBody'],true));
				$this->assertSame(1.0,$command['@http']['timeout']);
			}
			$this->assertSame($ids[0],$ids[1]);
			$this->assertNotSame($ids[0],$ids[2]);
			Z_CONFIG::$EMBEDDING_BACKFILL_QUEUE_URL = Z_CONFIG::$SDT_QUEUE_URL;
			try {
				Zotero_SdtFiles::requestSDT($this->libraryID,'ABCD2345',$this->sourceHash);
				$this->fail('Interactive and background queues must differ');
			}
			catch (Exception $e) { $this->assertSame('Separate semantic FIFOs required',$e->getMessage()); }
		}
		finally {
			Z_CONFIG::$SDT_QUEUE_URL = $queue;
			setTestGenerationQueues(...$background);
		}
	}

	public function testGenerationRequiresTwoDistinctFifos() {
		$original = setTestGenerationQueues();
		$indexing = Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL;
		try {
			Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
			foreach ([
				[TEST_LIVE_QUEUE_URL, '', 'Configure both generation FIFOs'],
				['', TEST_BACKFILL_QUEUE_URL, 'Configure both generation FIFOs'],
				[TEST_LIVE_QUEUE_URL, TEST_LIVE_QUEUE_URL, 'Separate semantic FIFOs required'],
				[TEST_INDEXING_QUEUE_URL, TEST_BACKFILL_QUEUE_URL, 'Separate semantic FIFOs required']
			] as [$live, $backfill, $error]) {
				setTestGenerationQueues($live, $backfill);
				try {
					Zotero_LibraryEmbeddingModels::validateQueueConfig();
					$this->fail('Incomplete or shared generation queues must be rejected');
				}
				catch (Exception $e) { $this->assertSame($error, $e->getMessage()); }
			}
		}
		finally {
			Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = $indexing;
			setTestGenerationQueues(...$original);
		}
	}

	public function testStoredWinnerIsReusableAndSourceIsRechecked() {
		$this->assertSame(['status'=>'registered'],$this->register($this->candidate()));
		$this->assertSame(['status'=>'registered'],$this->register($this->candidate(),20));
		$this->assertSame([self::PDF + ['bytes'=>14]],$this->records());
		$this->assertSame(1,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM sdtFiles WHERE sourceHash=?',$this->sourceHash));
		$wrong=$this->request(); $wrong->md5=str_repeat('0',32);
		$this->assertSame(['status'=>'discarded'],Zotero_SdtFiles::lookup($wrong));
		$item=Zotero_Items::get($this->libraryID,$this->itemID);
		$this->assertFalse(Zotero_Storage::getDownloadURL($item,300,$wrong->md5));
	}
	// The ZIP keeps its registered package hash. Changing the item's hash detaches the old binding.
	public function testSourceReasonsDiscardUnavailableWorkerWork() {

		Zotero_DB::query('UPDATE storageFiles SET zip=1 WHERE storageFileID=?',$this->fileID);
		$this->assertSame($this->sourceHash,Zotero_SdtFiles::getFileSource($this->libraryID,'ABCD2345')[0]['md5']);
		Zotero_DB::query('UPDATE storageFiles SET zip=0 WHERE storageFileID=?',$this->fileID);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item=Zotero_Items::get($this->libraryID,$this->itemID);
		$item->attachmentStorageHash=str_repeat('0',32); $item->save(); Zotero_DB::commit();
		$this->assertSame([null, null], Zotero_SdtFiles::getFileSource($this->libraryID,'ABCD2345'));
		$this->assertSame(['status'=>'discarded'], Zotero_SdtFiles::lookup($this->request()));
	}

	// Both HTTP lookup boundaries reject malformed context before resolving storage or admitting work.
	public function testLookupControllersValidateAttachmentContext() {
		require_once 'mvc/Controller.inc.php';
		require_once __DIR__.'/../../../controllers/SdtController.php';
		require_once __DIR__.'/../../../controllers/EmbeddingsController.php';
		foreach ([SdtController::class=>'lookup',EmbeddingsController::class=>'lookupAttachment'] as $class=>$action) {
			$reflection=new ReflectionClass($class);
			$controller=$reflection->newInstanceWithoutConstructor();
			foreach ([['libraryID'=>'1','itemKey'=>'ABCD2345'],['libraryID'=>$this->libraryID,'itemKey'=>'invalid']] as $body) {
				$reflection->getProperty('body')->setValue($controller,json_encode($body));
				try { $controller->$action(); $this->fail('Invalid context must be rejected at the HTTP boundary'); }
				catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
			}
		}
	}

	public function testLookupReturnsOriginalAndAllRecordsRegardlessOfItemMimeType() {
		$reply=Zotero_SdtFiles::lookup($this->request());
		$this->assertSame([],$reply['records']);
		$this->assertSame($this->sourceHash,$reply['source']['md5']);
		$this->assertStringContainsString($this->sourceHash,$reply['source']['downloadURL']);
		$this->assertArrayNotHasKey('zip',$reply['source']);
		$this->register($this->candidate());
		$other=$this->candidate(); $other->processorType=254;
		$this->register($other);
		Zotero_DB::query("UPDATE itemAttachments SET mimeType='application/octet-stream' WHERE itemID=?",$this->itemID,$this->shardID);
		$this->originalAvailable=false;
		$this->mock->append(new \Aws\S3\Exception\S3Exception('Storage unavailable',new \Aws\Command('HeadObject')));
		$reply=Zotero_SdtFiles::lookup($this->request());
		$this->assertNull($reply['source']['downloadURL']);
		$this->assertSame([1,254],array_column($reply['records'],'processorType'));
	}

	public function testSnapshotSourceUsesMainFilenameAndKeepsTheSharedWinner() {
		Zotero_DB::query("UPDATE storageFiles SET filename='ABCD2345.zip',zip=1 WHERE storageFileID=?",$this->fileID);
		Zotero_DB::query("UPDATE itemAttachments SET path='storage:article.html',mimeType='text/html' WHERE itemID=?",$this->itemID,$this->shardID);
		$reply=Zotero_SdtFiles::lookup($this->request());
		$this->assertSame('article.html',$reply['source']['filename']);
		$candidate=$this->candidate(); $candidate->processorType=3;
		$this->register($candidate);
		Zotero_DB::query("UPDATE itemAttachments SET path='storage:supplement.html' WHERE itemID=?",$this->itemID,$this->shardID);
		Zotero_Items::unload($this->itemID);
		$reply=Zotero_SdtFiles::lookup($this->request());
		$this->assertSame('supplement.html',$reply['source']['filename']);
		$this->assertSame(3,$reply['records'][0]['processorType']);
	}

	public function testNewerFailureLeavesEarlierSuccessAvailable() {
		$this->register($this->candidate());
		$new=$this->candidate(); $new->processorVersion=16; $new->failureCode=1;
		$this->register($new);
		$spec=array_replace(self::PDF,['processorVersion'=>16]);
		$this->assertSame([$spec+['failureCode'=>1],self::PDF+['bytes'=>14]],$this->records());
		$this->assertSame(15,Zotero_SdtFiles::readerOutcome($this->sourceHash,1)['artifact']['processorVersion']);
		unset($new->failureCode);
		$this->register($new,16);
		$new->failureCode=2; $this->register($new);
		$this->assertSame([$spec+['bytes'=>16],self::PDF+['bytes'=>14]],$this->records());
		$this->assertSame(16,Zotero_SdtFiles::readerOutcome($this->sourceHash,1)['artifact']['processorVersion']);
	}

	// Ready delivery signs the selected immutable key only after checking item access, without fetching bytes.
	public function testReadyDownloadRedirectsToAuthorizedArtifactWithoutObjectAccess() {
		$this->register($this->candidate());
		foreach (['1.9.0','1.10.0'] as $schema) {
			$candidate=$this->candidate();
			$candidate->schemaVersion=$schema;
			$this->register($candidate);
		}
		Z_CONFIG::$READ_ONLY = true;
		require_once 'mvc/Controller.inc.php';
		require_once __DIR__.'/../../../controllers/SdtController.php';
		$permissions=$this->createMock(Zotero_Permissions::class);
		$permissions->expects($this->exactly(2))->method('canAccessObject')->willReturnOnConsecutiveCalls(true,false);
		$controller=new class($this->libraryID,$permissions) extends SdtController {
			public function __construct($libraryID,$permissions) {
				$this->objectLibraryID=$libraryID;
				$this->objectKey='ABCD2345';
				$this->permissions=$permissions;
			}
			protected function redirect($url,$httpCode=302) {
				throw new RuntimeException($url,$httpCode);
			}
		};
		try {
			$controller->download();
			$this->fail('Ready delivery must redirect');
		}
		catch (RuntimeException $e) {
			$this->assertSame(302,$e->getCode());
			$url=parse_url($e->getMessage());
			$this->assertSame('https',$url['scheme']);
			$this->assertSame('sdt-test.s3.amazonaws.com',$url['host']);
			$this->assertSame('/'.$this->sourceHash.'/1/1.10.0/1/15.sdt',$url['path']);
			parse_str($url['query'],$query);
			$this->assertSame('60',$query['X-Amz-Expires']);
			$this->assertSame('application/octet-stream',$query['response-content-type']);
			$this->assertSame('private, no-store',$query['response-cache-control']);
		}
		$this->assertNull($this->mock->getLastCommand()); // Registration and ready delivery perform no S3 requests.
		$this->expectException(HTTPException::class); $this->expectExceptionCode(404);
		$controller->download();
	}

	public function testDownloadReportsPendingFailureAndQueueErrors() {
		require_once 'mvc/Controller.inc.php';
		require_once __DIR__.'/../../../controllers/SdtController.php';
		$permissions=$this->createMock(Zotero_Permissions::class);
		$permissions->method('canAccessObject')->willReturn(true);
		$controller=new class($this->libraryID,$permissions) extends SdtController {
			public function __construct($libraryID,$permissions) {
				$this->objectLibraryID=$libraryID;
				$this->objectKey='ABCD2345';
				$this->permissions=$permissions;
			}
			protected function end() {
				throw new RuntimeException('SDT response',$this->responseCode);
			}
		};
		$reply=function () use ($controller) {
			ob_start();
			try { $controller->download(); }
			catch (RuntimeException $e) {
				$this->assertSame('SDT response',$e->getMessage());
				$body=ob_get_contents();
				return [$e->getCode(),$e->getCode() === 422 ? json_decode($body,true,512,JSON_THROW_ON_ERROR) : $body];
			}
			finally { ob_end_clean(); }
		};
		$queue=Z_CONFIG::$SDT_QUEUE_URL;
		Z_CONFIG::$SDT_QUEUE_URL='https://sqs.us-east-1.amazonaws.com/123456789012/interactive.fifo';
		try {
			$this->mock->append(new \Aws\Result(['MessageId'=>'confirmed']));
			Z_CONFIG::$READ_ONLY = true;
			$this->assertSame([503,htmlspecialchars(Z_CONFIG::$MAINTENANCE_MESSAGE,ENT_COMPAT)],$reply());
			$this->assertNull($this->mock->getLastCommand());
			Z_CONFIG::$READ_ONLY = false;
			$this->assertSame([202,''],$reply());
			$this->assertSame($this->sourceHash,json_decode($this->mock->getLastCommand()['MessageBody'],true,512,JSON_THROW_ON_ERROR)['md5']);
			$cause=new RuntimeException('Queue unavailable');
			$this->mock->append($cause);
			try { $controller->download(); $this->fail('Queue failure must not report pending'); }
			catch (HTTPException $e) {
				$this->assertSame(503,$e->getCode());
				$this->assertSame($cause,$e->getPrevious());
			}
			$failure=$this->candidate(); $failure->failureCode=1;
			$this->register($failure);
			$lastCommand=$this->mock->getLastCommand();
			$this->assertSame([422,['status'=>'failed','sourceHash'=>$this->sourceHash,'failureCode'=>1]],$reply());
			$this->assertSame($lastCommand,$this->mock->getLastCommand());
		}
		finally { Z_CONFIG::$SDT_QUEUE_URL=$queue; }
	}

	public function testFailureCanBecomeSuccessWithoutObjectMetadata() {
		foreach ([null,'../source',str_repeat('A',32)] as $sourceHash) {
			$b=$this->candidate(); $b->sourceHash=$sourceHash;
			try { Zotero_SdtFiles::register($b); $this->fail('Registration needs a lowercase MD5'); }
			catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		}
		foreach ([0,-1,256,1.5,'1'] as $code) {
			$b=$this->candidate(); $b->failureCode=$code;
			try { $this->register($b); $this->fail('Failure code must be a positive byte integer'); }
			catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		}
		$b=$this->candidate(); $b->failureCode=255;
		$this->assertSame(['status'=>'registered'],$this->register($b));
		$this->assertSame(255,$this->records()[0]['failureCode']);
		$b->processorVersion++;
		$this->assertSame(['status'=>'registered'],$this->register($b));
		try { $this->register($this->candidate(),0); $this->fail('Empty output must fail'); }
		catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		$bytes = 67_108_865;
		$this->assertSame(['status'=>'registered'], $this->register($this->candidate(), $bytes));
		$this->assertSame($bytes, $this->records()[1]['bytes']);
	}
	// Deleting the requesting library leaves the extraction reusable by other libraries.
	public function testRegistrationSurvivesDeletedOriginButLookupRemainsObsolete() {
		Zotero_DB::query('DELETE FROM users WHERE userID=?',$this->userID);
		Zotero_DB::query('DELETE FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shardID);
		Zotero_DB::query('DELETE FROM libraries WHERE libraryID=?',$this->libraryID);
		$b=$this->candidate(); $b->failureCode=255;
		$this->assertSame(['status'=>'registered'],$this->register($b));
		$this->assertSame(255,Zotero_SdtFiles::readerOutcome($this->sourceHash,1)['failureCode']);
		$this->assertSame(['status'=>'registered'],$this->register($this->candidate()));
		$this->assertSame('ready',Zotero_SdtFiles::readerOutcome($this->sourceHash,1)['status']);
		$this->assertSame([null,null],Zotero_SdtFiles::getFileSource($this->libraryID,'ABCD2345'));
		$this->assertSame(['status'=>'discarded'],Zotero_SdtFiles::lookup($this->request()));
	}
}
