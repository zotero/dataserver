<?php

/**
 * Database tests for item embedding discovery, publication, synchronization, and processing
 * demand. Exercises real item edits and controlled queue responses to guard source validity,
 * access checks, and separation from ordinary metadata-sync versions.
 */

require_once 'include/bootstrap.inc.php';
require_once __DIR__ . '/../../../model/Error.inc.php';

class ItemEmbeddingsTest extends \PHPUnit\Framework\TestCase {
	private $libraryID;
	private $shardID;
	private $userID;
	private $itemID;
	private $originalQueues;
	private $originalModels;
	private $ownedLibraries = [];
	private $groupIDs = [];
	private $textItemIDs = [];

	public function setUp(): void {
		require 'include/config.inc.php';
		$testLibraryID = Zotero_Users::getLibraryIDFromUserID($config['userID']);
		$this->shardID = Zotero_Shards::getByLibraryID($testLibraryID);
		$this->originalQueues = setTestGenerationQueues();
		$this->originalModels = Z_CONFIG::$EMBEDDING_MODELS;
		Z_CONFIG::$EMBEDDING_MODELS = [1 => ['modelId' => 'test/fixture', 'revision' => str_repeat('0',40), 'dimensions' => 3], 2 => ['modelId' => 'test/fixture', 'revision' => str_repeat('0',40), 'dimensions' => 3]];
		$this->libraryID = Zotero_Libraries::add('user', $this->shardID);
		$this->ownedLibraries[] = $this->libraryID;
		$this->userID = 1000000000 + $this->libraryID;
		Zotero_DB::query('INSERT INTO users (userID,libraryID,username) VALUES (?,?,?)',
			[$this->userID, $this->libraryID, 'semantic-test-' . $this->libraryID]);
		Zotero_DB::query('UPDATE shardLibraries SET version=10 WHERE libraryID=?', $this->libraryID, $this->shardID);
		$this->itemID = Zotero_ID::get('items');
		Zotero_DB::query('INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) '
			. "VALUES (?,?,2,'ABCD2345',10,NOW(),NOW(),NOW())", [$this->itemID, $this->libraryID], $this->shardID);
		$this->seedFields();
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,1,NOW())',$this->libraryID, $this->shardID);
	}

	public function tearDown(): void {
		setTestGenerationQueues(...$this->originalQueues);
		Z_CONFIG::$EMBEDDING_MODELS = $this->originalModels;
		Zotero_DB::rollback(true);
		if ($this->itemID) {
			Zotero_Items::unload($this->itemID);
		}
		foreach ($this->textItemIDs as $id) Zotero_Items::unload($id);
		Zotero_DB::query('DELETE FROM users WHERE userID=? AND libraryID=?', [$this->userID, $this->libraryID]);
		foreach ($this->groupIDs as $groupID) {
			Zotero_DB::query('DELETE FROM groupUsers WHERE groupID=?', $groupID);
			Zotero_DB::query('DELETE FROM `groups` WHERE groupID=?', $groupID);
		}
		foreach ($this->ownedLibraries as $libraryID) {
			Zotero_DB::query('DELETE FROM shardLibraries WHERE libraryID=?', $libraryID, $this->shardID);
			Zotero_DB::query('DELETE FROM libraries WHERE libraryID=?', $libraryID);
		}
	}

	private function seedFields() {
		foreach ([110 => 'Solar energy storage', 90 => 'A short study of thermal storage.'] as $fieldID => $value) {
			Zotero_DB::query('REPLACE INTO itemData (itemID,fieldID,value,itemDataValueHash) VALUES (?,?,?,MD5(?))',
				[$this->itemID, $fieldID, $value, $value], $this->shardID);
		}
	}

	private function candidate() {
		return (object) ['itemKey' => 'ABCD2345', 'itemVersion' => (int) Zotero_DB::valueQuery(
			'SELECT version FROM items WHERE itemID=?', $this->itemID, $this->shardID),
			'inputHash'=>hash('sha256','fixture text'),'vector' => [1, 0, 0]];
	}

	private function changes($params = []) {
		return Zotero_ItemEmbeddings::getChanges($this->libraryID,
			array_merge(['modelVersion' => 1], $params));
	}

	private function requestModel($libraryID) {
		$aws=Z_Core::$AWS;
		$mock=new \Aws\MockHandler(); $mock->append(new \Aws\Result(['MessageId'=>'activation']));
		setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],'handler'=>$mock]));
		try { Zotero_LibraryEmbeddingModels::request($libraryID,1); }
		finally { setTestAWSSDK($aws); }
	}

	public function testEmbeddingsNotificationUsesLibraryTopic() {
		$userID = $this->userID;
		$libraryID = $this->libraryID;
		$baseURI = Z_CONFIG::$BASE_URI;
		$redisHosts = Z_CONFIG::$REDIS_HOSTS;
		$active = true;
		$messages = [];
		// The observer retains this receiver across tests. Stop capturing messages when this test ends.
		Zotero_NotifierObserver::addMessageReceiver(function ($channel, $message) use (&$active, &$messages) {
			if ($active) $messages[] = [$channel, json_decode($message, true)];
		});
		try {
			Z_CONFIG::$BASE_URI = 'https://zotero.org/';
			Z_CONFIG::$REDIS_HOSTS = [];
			Zotero_Notifier::trigger('embeddings', 'library', $libraryID, [$libraryID => ['embeddingsVersion' => 7]]);
			$topic = '/users/' . $userID;
			$this->assertSame([[$topic, ['event' => 'embeddingsUpdated', 'topic' => $topic, 'embeddingsVersion' => 7]]], $messages);
		}
		finally {
			$active = false;
			Z_CONFIG::$BASE_URI = $baseURI;
			Z_CONFIG::$REDIS_HOSTS = $redisHosts;
		}
	}

	// A walk keeps its upper version even when later publications arrive.
	public function testFeedUsesBoundedVersionRanges() {
		$first=$this->candidate(); $second=$this->addItem('WXYZ2345');
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$first,$second]);
		$page=$this->changes(['limit'=>1]);
		$this->assertSame(2,$page['embeddingsVersion']);
		$this->assertSame(1,$page['nextSince']);
		$this->assertSame(1,$page['items'][0]['embeddingsVersion']);
		$this->assertArrayNotHasKey('itemVersion',$page['items'][0]);
		foreach ([[2,1],[3,2]] as [$since,$until]) {
			try { $this->changes(['sinceEmbeddingsVersion'=>$since,'untilEmbeddingsVersion'=>$until]); $this->fail('Range must advance'); }
			catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		}
		try { $this->changes(['untilEmbeddingsVersion'=>3]); $this->fail('Unavailable head must not advance progress'); }
		catch (HTTPException $e) { $this->assertSame(503,$e->getCode()); }
		$third=$this->addItem('JKLM2345');
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$third]);
		$next=$this->changes(['sinceEmbeddingsVersion'=>$page['nextSince'],'untilEmbeddingsVersion'=>$page['embeddingsVersion'],'limit'=>1]);
		$this->assertSame(2,$next['embeddingsVersion']);
		$this->assertSame('WXYZ2345',$next['items'][0]['itemKey']);
		$this->assertNull($next['nextSince']);
		$this->assertSame('JKLM2345',$this->changes(['sinceEmbeddingsVersion'=>2])['items'][0]['itemKey']);
		$item=Zotero_Items::get($this->libraryID,$this->itemID);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID); $item->updateVersion($this->userID); Zotero_DB::commit();
		$preserved=$this->changes()['items'][0];
		$this->assertSame($page['items'][0],$preserved);
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$first]));
		$this->edit('title','Updated solar study');
		$this->assertSame($preserved,$this->changes()['items'][0]);
		$replacement=$this->candidate(); $replacement->expectedPublicationVersion=1;
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$replacement]);
		$changed=$this->changes(['sinceEmbeddingsVersion'=>3])['items'][0];
		$this->assertArrayNotHasKey('itemVersion',$changed);
		$this->assertSame(4,$changed['embeddingsVersion']);
		$this->assertArrayNotHasKey('inputHash',$changed);
	}

	public function testWideVectorsFitThePublicFeedByteBudget() {
		Z_CONFIG::$EMBEDDING_MODELS[1]['dimensions'] = 8192;
		$vector = str_repeat(pack('g', 0.99999994), 8192);
		for ($version = 1; $version <= 25; $version++) {
			$item = $this->addItem(Zotero_ID::getKey());
			Zotero_DB::query('INSERT INTO itemEmbeddings (itemID,libraryID,modelVersion,embeddingsVersion,inputHash,checkedItemVersion,vector) '
				. 'SELECT itemID,libraryID,1,?,?,version,? FROM items WHERE libraryID=? AND `key`=?',
				[$version, hash('sha256','fixture text',true), $vector, $this->libraryID, $item->itemKey], $this->shardID);
		}
		Zotero_DB::query('UPDATE shardLibraries SET embeddingsVersion=25 WHERE libraryID=?', $this->libraryID, $this->shardID);
		$first = $this->changes();
		$this->assertLessThanOrEqual(1048576, strlen(json_encode($first['items'], JSON_UNESCAPED_SLASHES)));
		$this->assertSame($vector, base64_decode($first['items'][0]['vector'], true));
		$this->assertNotNull($first['nextSince']);
		$last = $this->changes(['sinceEmbeddingsVersion' => $first['nextSince'], 'untilEmbeddingsVersion' => 25]);
		$this->assertNull($last['nextSince']);
		$this->assertSame(range(1, 25), array_column(array_merge($first['items'], $last['items']), 'embeddingsVersion'));
	}

	public function testRollingBackTitleEditRestoresCheckedItemVersion() {
		Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$this->candidate()]);
		$checked = $this->row()['checkedItemVersion'];
		$this->assertNotNull($checked);

		Zotero_DB::beginTransaction();
		$this->edit('title', 'Edited title');
		$this->assertNull($this->row()['checkedItemVersion']);
		Zotero_DB::rollback();
		$this->assertSame($checked, $this->row()['checkedItemVersion']);
	}

	public function testFeedContinuationAfterNonzeroCheckpoint() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		$second=$this->addItem('WXYZ2345'); $third=$this->addItem('EFGH2345');
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$second,$third]);
		$first=$this->changes(['sinceEmbeddingsVersion'=>1,'limit'=>1]);
		$this->assertSame(3,$first['embeddingsVersion']);
		$this->assertSame(2,$first['nextSince']);
		$last=$this->changes(['sinceEmbeddingsVersion'=>$first['nextSince'],'untilEmbeddingsVersion'=>3,'limit'=>1]);
		$this->assertSame(3,$last['embeddingsVersion']);
		$this->assertNull($last['nextSince']);
		$this->assertSame(['WXYZ2345','EFGH2345'],array_column(array_merge($first['items'],$last['items']),'itemKey'));
		$this->assertSame($this->changes(['sinceEmbeddingsVersion'=>1])['items'],array_merge($first['items'],$last['items']));
	}

	public function testMissingRegistrationPreservesPublishedResultsAndRejectsNewWork() {
		Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$this->candidate()]);
		$unpublished = $this->addItem('WXYZ2345');
		Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=?', $this->libraryID, $this->shardID);
		foreach ([1, 2] as $model) {
			$this->assertSame(['status'=>'discarded'], $this->work($this->libraryID, $model));
			$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID, $model, [$unpublished]));
		}
		$this->assertSame(['ABCD2345'], array_column($this->changes()['items'], 'itemKey'));
	}

	public function testFeedDoesNotRewindOnReplicaLag() {
		$this->expectException(HTTPException::class);
		$this->expectExceptionCode(503);
		$this->changes(['sinceEmbeddingsVersion' => 1]);
	}

	public function testFeedAcceptsCheckpointWithoutExtraState() {
		$this->assertSame([],$this->changes(['key'=>'controller-authenticated','session'=>'controller-authenticated','auth'=>1,'v'=>3,'format'=>'json'])['items']);
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		$this->assertSame([],$this->changes(['sinceEmbeddingsVersion'=>1])['items']);
	}

	// Byte-limited pages keep whole inputs; an undersized request must not silently skip content.
	public function testDiscoveryBoundsSerializedDataWithoutStarvingLaterItems() {
		$this->edit('title', str_repeat('x', 8192));
		$other = $this->addItem('WXYZ2345');
		$id = Zotero_DB::valueQuery('SELECT itemID FROM items WHERE libraryID=? AND `key`=?', [$this->libraryID,$other->itemKey], $this->shardID);
		Zotero_DB::query("UPDATE itemData SET value='Short title' WHERE itemID=? AND fieldID=110",$id,$this->shardID);
		$body=(object)['sinceVersion'=>0,'maxItems'=>100,'scanLimit'=>100,'regularItems'=>true,
			'maxResponseBytes'=>2048];
		try {
			Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
			$this->fail('Increase the response limit rather than losing content');
		}
		catch (HTTPException $e) { $this->assertSame(413,$e->getCode()); }
		Zotero_DB::query('UPDATE itemData SET value=? WHERE itemID IN (?,?) AND fieldID=110',
			[str_repeat('x',600),$this->itemID,$id],$this->shardID);
		$body->maxResponseBytes=strlen(json_encode($this->work($this->libraryID)['items'][0]))+600;
		$first=Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
		$this->assertCount(1,$first['items']);
		$this->assertNotNull($first['nextCursor']);
		$body->upperVersion=$first['upperVersion']; $body->after=$first['nextCursor'];
		$last=Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
		$this->assertCount(1,$last['items']);
		$this->assertNotSame($first['items'][0]['itemKey'],$last['items'][0]['itemKey']);
		$this->assertNull($last['nextCursor']);
		Zotero_DB::query('UPDATE itemData SET value=? WHERE itemID=? AND fieldID=110',[str_repeat('x',8192),$id],$this->shardID);
		unset($body->after,$body->upperVersion);
		$partial=Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
		$this->assertCount(1,$partial['items']);
		$body->after=$partial['nextCursor']; $body->upperVersion=$partial['upperVersion'];
		try { Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body); $this->fail('Oversized input must fail at its own position'); }
		catch (HTTPException $e) { $this->assertSame(413,$e->getCode()); }
		$body->maxResponseBytes=4194304; $body->maxItems=1;
		unset($body->after,$body->upperVersion);
		$bounded=Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
		$this->assertCount(1,$bounded['items']);
		$this->assertSame($bounded['items'][0]['position'],$bounded['nextCursor']);
	}

	public function testSerializedItemVersionRemainsAnIntegerAtTheUint32Limit() {
		Zotero_DB::query('UPDATE items SET version=4294967295 WHERE itemID=?',$this->itemID,$this->shardID);
		Zotero_DB::query('UPDATE shardLibraries SET version=4294967295 WHERE libraryID=?',$this->libraryID,$this->shardID);
		$item=$this->work($this->libraryID)['items'][0];
		$this->assertSame(4294967295,$item['position'][0]);
		$this->assertSame($item['position'][0],$item['data']['version']);
	}

	// Notes/annotations use the ordinary item protocol; fixture HTML is already sanitized.
	private function addTextItem($key, $type, $parentID, $text) {
		$id = Zotero_ID::get('items');
		$this->textItemIDs[] = $id;
		Zotero_DB::query('INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) '
			. 'VALUES (?,?,?,?,10,NOW(),NOW(),NOW())',[$id,$this->libraryID,Zotero_ItemTypes::getID($type),$key],$this->shardID);
		if ($type === 'note') {
			Zotero_DB::query("INSERT INTO itemNotes (itemID,sourceItemID,note,noteSanitized,title,hash) VALUES (?,?,?,'','Fixture',MD5(?))",
				[$id,$parentID,$text,$text],$this->shardID);
		}
		else {
			Zotero_DB::query("INSERT INTO itemAnnotations (itemID,parentItemID,type,text,comment,color,pageLabel,sortIndex,position) "
				. "VALUES (?,?,'highlight',?,'Comment','ffff00','1','00000|000000|00000','{\"pageIndex\":0,\"rects\":[[0,0,10,10]]}')",
				[$id,$parentID,$text],$this->shardID);
		}
		Zotero_Items::setTopLevelItem([$id],$this->itemID,$this->shardID);
		return [$id,(object)['itemKey'=>$key,'itemVersion'=>10,'inputHash'=>hash('sha256','fixture text'),'vector'=>[1,0,0]]];
	}

	public function testNotesAndAnnotationsPublishEmptyOutcomesAndInvalidateRelevantEdits() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		[$noteID,$note] = $this->addTextItem('NNTE2345','note',$this->itemID,'<p></p>');
		$attachment = $this->addItem('ATCH2345');
		$attachmentID = Zotero_DB::valueQuery('SELECT itemID FROM items WHERE libraryID=? AND `key`=?',[$this->libraryID,$attachment->itemKey],$this->shardID);
		Zotero_DB::query('UPDATE items SET itemTypeID=? WHERE itemID=?',[Zotero_ItemTypes::getID('attachment'),$attachmentID],$this->shardID);
		Zotero_DB::query("INSERT INTO itemAttachments (itemID,sourceItemID,linkMode,mimeType,path) VALUES (?,?,'IMPORTED_FILE','application/pdf','storage:fixture.pdf')",[$attachmentID,$this->itemID],$this->shardID);
		[$annotationID,$annotation] = $this->addTextItem('ANNT2345','annotation',$attachmentID,'Quoted text');
		$this->assertSame([], $this->work($this->libraryID,1,false)['items']);
		$inputs = array_column($this->work($this->libraryID)['items'],'data','itemKey');
		$this->assertSame([$note->itemKey,$annotation->itemKey],array_keys($inputs));
		$this->assertSame('', $inputs[$note->itemKey]['note']);
		$this->assertSame('Quoted text', $inputs[$annotation->itemKey]['annotationText']);
		$this->assertSame('Comment', $inputs[$annotation->itemKey]['annotationComment']);
		$note->vector = null;
		$note->inputHash = hash('sha256','');
		$annotation->inputHash = hash('sha256',"Quoted text\n\nComment");
		$result = Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$note,$annotation]);
		$this->assertSame(3,$result);
		$this->assertSame([], $this->work($this->libraryID)['items']);
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$note,$annotation]));
		$feed = array_column($this->changes()['items'],null,'itemKey');
		$this->assertNull($feed['NNTE2345']['vector']);
		$this->assertSame(pack('g*',1,0,0),base64_decode($feed['ANNT2345']['vector'], true));
		$withoutNotes = Zotero_ItemEmbeddings::getChanges($this->libraryID,['modelVersion'=>1],false);
		$this->assertNotContains('NNTE2345',array_column($withoutNotes['items'],'itemKey'));
		$this->assertSame($result,$withoutNotes['embeddingsVersion']);
		// Missing vector is malformed, not an implicit empty success.
		$missing = clone $note; unset($missing->vector);
		try { Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$missing]); $this->fail('Outcome is required'); }
		catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		$item = Zotero_Items::get($this->libraryID,$annotationID);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item->annotationColor='#ff0000'; $item->save($this->userID); Zotero_DB::commit();
		$this->assertCount(3,$this->changes()['items']);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item->annotationText='Changed quote'; $item->save($this->userID); Zotero_DB::commit();
		$this->assertContains('ANNT2345',array_column($this->work($this->libraryID)['items'],'itemKey'));
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$annotation]));
		// Reverting the quote before processing restores the input of the published nonempty vector.
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item->annotationText='Quoted text'; $item->save($this->userID); Zotero_DB::commit();
		$item = Zotero_Items::get($this->libraryID,$noteID);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item->setNote(''); $item->save($this->userID); Zotero_DB::commit();
		$this->assertContains('NNTE2345',array_column($this->work($this->libraryID)['items'],'itemKey'));
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$note]));
		// <p></p> and an empty note have the same readable text. Even an attached search cache can reuse it.
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexCacheID=MD5(?) WHERE libraryID=? AND modelVersion=1',['test',$this->libraryID],$this->shardID);
		$pending = array_column($this->work($this->libraryID)['items'],null,'itemKey');
		$reuse = [];
		foreach ([$note,$annotation] as $original) {
			$p = $pending[$original->itemKey];
			$this->assertSame($original->inputHash, $p['inputHash']);
			$reuse[] = (object)['itemKey'=>$original->itemKey,'itemVersion'=>$p['data']['version'],
				'inputHash'=>$p['inputHash'],'expectedPublicationVersion'=>$p['expectedPublicationVersion'],'reuse'=>true];
		}
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,$reuse));
		$this->assertSame($result, $this->changes()['embeddingsVersion']);
		$this->assertSame([], $this->work($this->libraryID)['items']);
	}

	public function testReuseValidatesPublicationAndConfirmsOnlyCurrentWork() {
		$candidate = $this->candidate();
		$this->assertSame(1, Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$candidate]));
		$this->edit('shortTitle','Keyword change');
		$item = $this->work($this->libraryID)['items'][0];
		$reuse = (object)['itemKey'=>$item['itemKey'],'itemVersion'=>$item['data']['version'],
			'inputHash'=>$item['inputHash'],'expectedPublicationVersion'=>$item['expectedPublicationVersion'],'reuse'=>true];
		$page = (object)['sinceVersion'=>0,'upperVersion'=>$reuse->itemVersion,'itemIDs'=>[(string)$this->itemID],'final'=>true];
		$this->assertFalse($this->work($this->libraryID,1,false)['canConfirm']);
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[],$page,$confirmed);
		$this->assertFalse($confirmed);
		$wrong = clone $reuse; $wrong->inputHash = hash('sha256','different text');
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$wrong],$page,$confirmed);
		$this->assertFalse($confirmed);
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$reuse],$page,$confirmed));
		$this->assertTrue($confirmed);
		$this->edit('shortTitle','Another keyword change');
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$reuse]));
		$reuse->itemVersion = $this->work($this->libraryID)['items'][0]['data']['version'];
		// A cache attached since discovery needs to see the new keywords.
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexCacheID=MD5(?) WHERE libraryID=? AND modelVersion=1',['test',$this->libraryID],$this->shardID);
		$this->assertSame(2, Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$reuse]));
		$this->assertSame(pack('g*',1,0,0),$this->row()['vector']);
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$reuse]));
		$reuse->expectedPublicationVersion = 2;
		Zotero_DB::query('DELETE FROM itemEmbeddings WHERE itemID=?',$this->itemID,$this->shardID);
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$reuse]));
		$this->assertFalse($this->row());
	}

	public function testLargeNotesUseTheSamePrefixThroughDiscoveryAndIndexing() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		$text = str_repeat('界',499976) . ' distinctive final phrase';
		$prefix = str_repeat('界', 21845); // 65,535 bytes. The next character crosses the 64 KiB limit.
		$pageBudget = 100 * 1024; // One prefix per page.
		[, $first] = $this->addTextItem('NNTE2345','note',$this->itemID,$text);
		[, $second] = $this->addTextItem('NNTE2346','note',$this->itemID,$text);
		$body = (object)['sinceVersion'=>0,'maxItems'=>100,'scanLimit'=>100,
			'regularItems'=>true,'maxResponseBytes'=>$pageBudget];
		$page = Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
		$this->assertSame([$first->itemKey], array_column($page['items'],'itemKey'));
		$this->assertSame($prefix, $page['items'][0]['data']['note']);
		$this->assertSame($page['items'][0]['position'], $page['nextCursor']);
		$this->assertLessThanOrEqual($pageBudget,strlen(json_encode($page,Zotero_ItemEmbeddings::PAGE_JSON_FLAGS)));
		$body->after = $page['nextCursor'];
		$body->upperVersion = $page['upperVersion'];
		$page = Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
		$this->assertSame([$second->itemKey], array_column($page['items'],'itemKey'));
		$this->assertSame($prefix, $page['items'][0]['data']['note']);
		$this->assertNull($page['nextCursor']);
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$first,$second]);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),indexLastDemand=NOW() WHERE libraryID=? AND modelVersion=1',$this->libraryID, $this->shardID);
		$index = Zotero_SemanticSearch::indexing($this->libraryID,(object)['modelVersion'=>1,'limit'=>25,'maxResponseBytes'=>$pageBudget]);
		$this->assertCount(2,$index['items']); // Existing regular item and one note prefix.
		$this->assertSame($prefix,$index['items'][1]['data']['note']);
		$this->assertLessThanOrEqual($pageBudget,strlen(json_encode($index,Zotero_ItemEmbeddings::PAGE_JSON_FLAGS)));
		$this->assertSame(2,$index['acknowledgement']->to);
		$next = Zotero_SemanticSearch::indexing($this->libraryID,(object)['modelVersion'=>1,'limit'=>25,'maxResponseBytes'=>$pageBudget,'acknowledgement'=>$index['acknowledgement']]);
		$this->assertCount(1,$next['items']);
		$this->assertSame(3,$next['items'][0]['publicationVersion']);
		$this->assertSame($prefix,$next['items'][0]['data']['note']);
	}

	private function row() {
		return Zotero_DB::rowQuery('SELECT * FROM itemEmbeddings WHERE itemID=? AND modelVersion=?',
			[$this->itemID, 1], $this->shardID);
	}

	// Publishing embeddings must preserve these ordinary sync clocks and flags.
	private function ordinaryState() {
		return [
			Zotero_DB::rowQuery('SELECT version,lastUpdated FROM shardLibraries WHERE libraryID=?', $this->libraryID, $this->shardID),
			Zotero_DB::valueQuery('SELECT version FROM items WHERE itemID=?', $this->itemID, $this->shardID),
			Zotero_DB::valueQuery('SELECT hasData FROM libraries WHERE libraryID=?', $this->libraryID),
			Zotero_Libraries::getOriginalVersion($this->libraryID),
			Zotero_Libraries::getUpdatedVersion($this->libraryID)
		];
	}

	private function addItem($key) {
		$id = Zotero_ID::get('items');
		Zotero_DB::query('INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) '
			. 'SELECT ?,libraryID,itemTypeID,?,version,dateAdded,dateModified,serverDateModified FROM items WHERE itemID=?',
			[$id, $key, $this->itemID], $this->shardID);
		Zotero_DB::query('INSERT INTO itemData (itemID,fieldID,value,itemDataValueHash) SELECT ?,fieldID,value,itemDataValueHash FROM itemData WHERE itemID=?',
			[$id, $this->itemID], $this->shardID);
		$candidate = $this->candidate();
		$candidate->itemKey = $key;
		return $candidate;
	}

	private function edit($field, $value) {
		Zotero_DB::beginTransaction();
		Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item = Zotero_Items::getByLibraryAndKey($this->libraryID, 'ABCD2345');
		$item->setField($field, $value);
		$item->save();
		Zotero_DB::commit();
	}

	public function testAcceptanceAndRecomputedReplay() {
		$page = $this->work($this->libraryID, 1, true);
		$this->assertSame($page['items'][0]['itemKey'],$page['items'][0]['data']['key']);
		$this->assertSame($page['items'][0]['position'][0],$page['items'][0]['data']['version']);
		$this->assertSame('Solar energy storage', $page['items'][0]['data']['title']);
		$this->assertSame('A short study of thermal storage.', $page['items'][0]['data']['abstractNote']);
		$before = $this->ordinaryState();
		$this->assertSame(0, (int) Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?', $this->libraryID, $this->shardID));
		$candidate = $this->candidate();
		$candidate->vector = [1.23456789, 0, 0];
		$first = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$candidate]);
		$this->assertSame(1, $first);
		$candidate->vector = [0, 1, 0];
		$replay = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$candidate]);
		$this->assertNull($replay);
		$this->assertSame(pack('g*', 1.23456789, 0, 0), $this->row()['vector']);
		$this->assertSame([], $this->work($this->libraryID, 1, true)['items']);
		$this->assertSame($before, $this->ordinaryState());
	}

	public function testProcessPublishesBeforeDiscoveryAndReplaysAfterAReadFailure() {
		require_once 'mvc/Controller.inc.php';
		require_once __DIR__.'/../../../controllers/EmbeddingsController.php';
		$controller = new class($this->libraryID) extends EmbeddingsController {
			public function __construct($id) { $this->objectLibraryID = $id; }
			public function exchange($request) {
				$this->body = json_encode(['modelVersion'=>1] + $request, JSON_THROW_ON_ERROR);
				ob_start();
				try {
					$this->process();
					return json_decode(ob_get_contents(),true,512,JSON_THROW_ON_ERROR);
				}
				finally { ob_end_clean(); }
			}
			protected function end() {}
		};
		$proof = ['sinceVersion'=>0,'upperVersion'=>10,'final'=>false,'itemIDs'=>[(string)$this->itemID]];
		$import = ['items'=>[$this->candidate()],'coverage'=>$proof];
		$next = ['sinceVersion'=>0,'upperVersion'=>10,'maxItems'=>10,'scanLimit'=>10,'regularItems'=>true,'maxResponseBytes'=>8192];
		$uploads = ['pendingAttachments'=>true,'limit'=>100];
		foreach ([['next'=>['scanLimit'=>0]+$next], ['next'=>$next,'endOfTurn'=>true],
				['next'=>$uploads], ['next'=>['afterItemID'=>'1']+$uploads,'import'=>['items'=>$import['items'],'coverage'=>['final'=>true]+$proof]],
				['next'=>$next,'import'=>['items'=>$import['items'],'coverage'=>['final'=>true]+$proof]]] as $invalid) {
			try { $controller->exchange($invalid + ['import'=>$import]); $this->fail('Malformed request committed'); }
			catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		}
		$this->assertSame(0,$this->changes()['embeddingsVersion']);

		[$noteID,$note] = $this->addTextItem('NNTE2345','note',$this->itemID,str_repeat('界',800));
		$next['after'] = [10,(string)$this->itemID];
		$small = ['maxResponseBytes'=>1024] + $next;
		for ($i=0; $i<2; $i++) {
			try { $controller->exchange(['import'=>$import,'next'=>$small]); $this->fail('Oversized next page must fail'); }
			catch (HTTPException $e) { $this->assertSame(413,$e->getCode()); }
			$this->assertSame(1,$this->changes()['embeddingsVersion']);
		}
		$reply = $controller->exchange(['import'=>$import,'next'=>$next]);
		$this->assertTrue($reply['confirmed']);
		$this->assertSame(['NNTE2345'],array_column($reply['next']['items'],'itemKey'));
		$this->assertSame(1,$this->changes()['embeddingsVersion']);
		$this->assertNull($this->changes()['coveredLibraryVersion']);
		Zotero_DB::query('UPDATE shardLibraries SET version=11 WHERE libraryID=?', $this->libraryID, $this->shardID);
		$last = ['items'=>[$note],'coverage'=>['final'=>true,'itemIDs'=>[(string)$noteID]] + $proof];
		$handoff = $controller->exchange(['import'=>$last,'next'=>$uploads]);
		$this->assertTrue($handoff['confirmed']);
		$this->assertSame(['items'=>[]],$handoff['next']);
		$this->assertEquals(10,Zotero_LibraryEmbeddingModels::rows($this->libraryID,$this->shardID)[1]['coveredLibraryVersion']);
	}

	public function testClearingLibraryDataPreservesDemandAndPublicationHead() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		$requested=Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID);
		$aws=Z_Core::$AWS;
		$bucket=Z_CONFIG::$S3_BUCKET_FULLTEXT;
		try {
			Z_CONFIG::$S3_BUCKET_FULLTEXT='fulltext-test';
			$mock=new \Aws\MockHandler([new \Aws\Result(['Contents'=>[],'IsTruncated'=>false])]);
			setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],'handler'=>$mock]));
			Zotero_Libraries::clearAllData($this->libraryID);
			$this->assertSame($requested,Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID));
			$this->assertSame(1,(int)Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shardID));
			$this->assertFalse($this->row());
		}
		finally {
			setTestAWSSDK($aws);
			Z_CONFIG::$S3_BUCKET_FULLTEXT=$bucket;
		}
	}

	public function testFeedRejectsUnsupportedModel() {
		$this->expectException(HTTPException::class);
		$this->expectExceptionCode(400);
		$this->expectExceptionMessage('Unsupported embedding model');
		$this->changes(['modelVersion' => '3']);
	}

	public function testInitialRequestsPinTheHeadEvenWithinTheRefreshHour() {
		$aws = Z_Core::$AWS;
		$sent = [];
		$mock = new \Aws\MockHandler([
			new RuntimeException('Queue unavailable'), new \Aws\Result(['MessageId'=>'retry']),
			new \Aws\Result(['MessageId'=>'new-head'])
		]);
		setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],
			'handler'=>function ($command,$request) use ($mock,&$sent) {
				$sent[] = $command->toArray();
				return $mock($command,$request);
			}]));
		try {
			$lib = $this->libraryID;
			$shard = $this->shardID;
			Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=?',$lib,$shard);
			Zotero_LibraryEmbeddingModels::request($lib,1);
			$clock = Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$lib,$shard);
			$this->assertNotEmpty($clock);
			$this->assertNull($this->changes()['coveredLibraryVersion']);
			Zotero_LibraryEmbeddingModels::request($lib,1);
			$proof = (object)['sinceVersion'=>0,'upperVersion'=>10,'itemIDs'=>[(string)$this->itemID],'final'=>true];
			Zotero_ItemEmbeddings::importItems($lib,1,[$this->candidate()],$proof,$confirmed);
			$this->assertTrue($confirmed);
			$this->assertSame(10,$this->changes()['coveredLibraryVersion']);
			Zotero_LibraryEmbeddingModels::request($lib,1);
			Zotero_DB::query('UPDATE shardLibraries SET version=11 WHERE libraryID=?',$lib,$shard);
			Zotero_LibraryEmbeddingModels::sourceChanged($lib,10,11);
			Zotero_LibraryEmbeddingModels::request($lib,1);
			$this->assertSame($clock,Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$lib,$shard));
			$bodies = array_map(fn($c) => json_decode($c['MessageBody'],true),$sent);
			$this->assertSame([TEST_BACKFILL_QUEUE_URL,TEST_BACKFILL_QUEUE_URL,TEST_LIVE_QUEUE_URL],array_column($sent,'QueueUrl'));
			$this->assertSame([0,0,10],array_column($bodies,'sinceVersion'));
			$this->assertSame([10,10,11],array_column($bodies,'upperVersion'));
			$this->assertSame($sent[0]['MessageDeduplicationId'],$sent[1]['MessageDeduplicationId']);
			$this->assertNotSame($sent[1]['MessageDeduplicationId'],$sent[2]['MessageDeduplicationId']);
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testEachModelUsesBackfillUntilItsFirstConfirmedScan() {
		$library = $this->libraryID;
		$shard = $this->shardID;
		$aws = Z_Core::$AWS;
		$mock = new \Aws\MockHandler();
		setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],'handler'=>$mock]));
		$request = function ($model, $queueURL) use ($library,$mock) {
			$mock->append(new \Aws\Result(['MessageId'=>'queued']));
			Zotero_LibraryEmbeddingModels::request($library,$model);
			$this->assertSame($queueURL, $mock->getLastCommand()['QueueUrl']);
		};
		try {
			$request(1,TEST_BACKFILL_QUEUE_URL);
			$request(2,TEST_BACKFILL_QUEUE_URL);
			$proof = (object)['sinceVersion'=>0,'upperVersion'=>0,'itemIDs'=>[],'final'=>true];
			Zotero_ItemEmbeddings::importItems($library,1,[],$proof,$confirmed);
			$this->assertTrue($confirmed);
			$request(1,TEST_LIVE_QUEUE_URL);
			$request(2,TEST_BACKFILL_QUEUE_URL);
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testDiscoveryIsReadOnlyAndRedisFailureDoesNotInterruptSync() {
		require_once 'mvc/Controller.inc.php';
		require_once __DIR__.'/../../../controllers/EmbeddingsController.php';
		$controller = new class($this->libraryID,$this->userID) extends EmbeddingsController {
			public function __construct($library,$user) {
				$this->objectLibraryID = $library;
				$this->userID = $user;
				$this->grantUserPermissions($user);
			}
			protected function end() {}
			public function fetch($params) {
				$_GET = $params;
				$this->responseCode = 200;
				ob_start();
				try {
					$this->changes();
					return [$this->responseCode,ob_get_contents()];
				}
				finally { ob_end_clean(); }
			}
		};
		$links = new ReflectionProperty(Z_Redis::class,'links');
		$previous = $links->getValue();
		$target = Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET;
		$params = $_GET;
		$offline = new class {
			public $attempts = 0;
			public function eval(...$args) {
				$this->attempts++;
				throw new RuntimeException('Offline');
			}
		};
		try {
			$links->setValue(null,['default'=>$offline] + $previous);
			Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET = 2;
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL,coveredLibraryVersion=10
				WHERE libraryID=?',$this->libraryID,$this->shardID);
			$rows = fn() => Zotero_LibraryEmbeddingModels::rows($this->libraryID,$this->shardID);
			$this->assertSame([204,''],$controller->fetch([]));
			$this->assertSame([200,'[]'],$controller->fetch(['modelVersion'=>'1','untilEmbeddingsVersion'=>'0']));
			$this->assertNull($rows()[1]['clientDemand']);
			$this->assertSame([200,'[]'],$controller->fetch(['modelVersion'=>'1','maxModelVersion'=>'1']));
			$this->assertSame(0,$offline->attempts);
			$this->assertSame([200,'[]'],$controller->fetch(['modelVersion'=>'1','maxModelVersion'=>'2']));
			$this->assertSame(1,$offline->attempts);
			$this->assertNotNull($rows()[1]['clientDemand']);
			$this->assertArrayNotHasKey(2,$rows());
		}
		finally {
			$_GET = $params;
			$links->setValue(null,$previous);
			Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET = $target;
		}
	}

	public function testAutomaticBackfillClaimsAreSharedButDoNotSuppressExplicitSync() {
		$lib = $this->libraryID;
		$shard = $this->shardID;
		$aws = Z_Core::$AWS;
		$jobs = [];
		$mock = new \Aws\MockHandler([
			new \Aws\Result(['MessageId'=>'automatic']), new \Aws\Result(['MessageId'=>'explicit']),
			new \Aws\Result(['MessageId'=>'retry'])
		]);
		setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],
			'handler'=>function ($command,$request) use ($mock,&$jobs) {
				$jobs[] = [$command['QueueUrl'],json_decode($command['MessageBody'])->upperVersion,Zotero_DB::transactionInProgress()];
				return $mock($command,$request);
			}]));
		try {
			$this->assertTrue(Zotero_LibraryEmbeddingModels::request($lib,2,automatic: true));
			Zotero_DB::query('UPDATE shardLibraries SET version=11 WHERE libraryID=?',$lib,$shard);
			$this->assertFalse(Zotero_LibraryEmbeddingModels::request($lib,2,automatic: true));
			$this->assertTrue(Zotero_LibraryEmbeddingModels::request($lib,2));
			// A crash after registration can leave an uncovered model with no queued message.
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NOW()-INTERVAL ? SECOND
				WHERE libraryID=? AND modelVersion=2',[Zotero_EmbeddingUpgrades::RETRY_SECONDS,$lib],$shard);
			$this->assertTrue(Zotero_LibraryEmbeddingModels::request($lib,2,automatic: true));
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL,coveredLibraryVersion=0
				WHERE libraryID=? AND modelVersion=2',$lib,$shard);
			$this->assertFalse(Zotero_LibraryEmbeddingModels::request($lib,2,automatic: true));
			$this->assertSame([[TEST_BACKFILL_QUEUE_URL,10,false],[TEST_BACKFILL_QUEUE_URL,11,false],
				[TEST_BACKFILL_QUEUE_URL,11,false]],$jobs);
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testFailedAdmissionBackdatesOnlyItsOwnUnfinishedRequest() {
		$lib = $this->libraryID;
		$shard = $this->shardID;
		$aws = Z_Core::$AWS;
		$duringSend = null;
		setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],
			'handler'=>function () use (&$duringSend) {
				if ($duringSend) $duringSend();
				throw new RuntimeException('Queue unavailable');
			}]));
		$row = fn() => Zotero_LibraryEmbeddingModels::rows($lib,$shard)[2];
		try {
			$this->assertFalse(Zotero_LibraryEmbeddingModels::request($lib,2,automatic: true));
			$this->assertTrue(Zotero_EmbeddingUpgrades::needsBackfill($row(), time()));
			$this->assertTrue((bool)$row()['clientRetained']);
			$duringSend = fn() => Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NOW()+INTERVAL 1 HOUR
				WHERE libraryID=? AND modelVersion=2',$lib,$shard);
			Zotero_LibraryEmbeddingModels::request($lib,2,automatic: true);
			$this->assertGreaterThan(time(),$row()['clientDemand']);
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL WHERE libraryID=? AND modelVersion=2',$lib,$shard);
			$duringSend = fn() => Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=0
				WHERE libraryID=? AND modelVersion=2',$lib,$shard);
			$start = time();
			Zotero_LibraryEmbeddingModels::request($lib,2,automatic: true);
			$this->assertEquals(0,$row()['coveredLibraryVersion']);
			$this->assertGreaterThanOrEqual($start,$row()['clientDemand']);
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testUpgradeCandidateAdmissionAcrossLibraries() {
		if (!getenv('ZOTERO_TEST_REDIS_PORT')) $this->markTestSkipped('Set ZOTERO_TEST_REDIS_PORT for the Redis integration test');
		$redis = new Redis();
		$redis->connect('127.0.0.1',(int)getenv('ZOTERO_TEST_REDIS_PORT'));
		$redis->setOption(Redis::OPT_PREFIX,'embedding-test-' . bin2hex(random_bytes(8)) . ':');
		$links = new ReflectionProperty(Z_Redis::class,'links');
		$previous = $links->getValue();
		$target = Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET;
		$aws = Z_Core::$AWS;
		$key = 'embeddingUpgradeCandidates:2';
		try {
			[$group] = $this->groupLibrary();
			[$inaccessible] = $this->groupLibrary(false);
			$permissions = new Zotero_Permissions($this->userID);
			$permissions->setPermission($this->libraryID,'files',true);
			$links->setValue(null,['default'=>$redis] + $previous);
			Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET = 2;
			$nominate = fn($row) => Zotero_EmbeddingUpgrades::nominate($this->userID,$permissions,2,$row);
			$nominate(null);
			$this->assertSame(0,$redis->zCard($key));
			$permissions->setPermission(0,'library',true);
			$nominate(['coveredLibraryVersion'=>0]);
			$nominate(['clientDemand'=>time()]);
			$this->assertSame(0,$redis->zCard($key));
			// Fill the set with expired candidates, oldest first.
			$expired = time() - 86400;
			$candidates = [];
			for ($id = 1; $id <= 1000; $id++) {
				$candidates[] = $expired - 1000 + $id;
				$candidates[] = $id;
			}
			$redis->zAdd($key,...$candidates);
			$nominate(null);
			$nominate(null);
			$this->assertSame(1000,$redis->zCard($key));
			$this->assertSame(['2'],$redis->zRange($key,0,0));
			$this->assertSame([(string)$this->userID],$redis->zRange($key,-1,-1));
			$this->assertGreaterThan(0,$redis->ttl($key));
			$jobs = [];
			$mock = new \Aws\MockHandler([new \Aws\Result(['MessageId'=>'personal']),new \Aws\Result(['MessageId'=>'group'])]);
			setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],
				'handler'=>function ($command,$request) use ($mock,&$jobs) {
					$jobs[] = json_decode($command['MessageBody'])->libraryID;
					return $mock($command,$request);
				}]));
			$this->assertSame('queued',Zotero_EmbeddingUpgrades::admit());
			$this->assertSame(0,$redis->zCard($key));
			$nominate(null); // Stale replica. Admission rechecks demand on the primary.
			// A batch of stale candidates should not trigger the empty-set cooldown.
			foreach ([1,2,3,4,5] as $id) $redis->zAdd($key,time(),$this->userID+$id);
			$this->assertSame('retry',Zotero_EmbeddingUpgrades::admit());
			$this->assertSame('empty',Zotero_EmbeddingUpgrades::admit());
			$this->assertSame([$this->libraryID,$group],$jobs);
			$this->assertSame([],Zotero_LibraryEmbeddingModels::rows($inaccessible,$this->shardID));
		}
		finally {
			$links->setValue(null,$previous);
			setTestAWSSDK($aws);
			Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET = $target;
			$redis->del($key);
			$redis->close();
		}
	}

	public function testLeaseRefreshCoalescesOneHour() {
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=10 WHERE libraryID=?',$this->libraryID,$this->shardID);
		$before = Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID);
		Zotero_LibraryEmbeddingModels::request($this->libraryID,1);
		$this->assertSame($before,Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID));
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=DATE_SUB(NOW(),INTERVAL 2 HOUR) WHERE libraryID=?',$this->libraryID, $this->shardID);
		$before = Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID);
		$readOnly = Z_CONFIG::$READ_ONLY;
		try {
			Z_CONFIG::$READ_ONLY = true;
			Zotero_LibraryEmbeddingModels::request($this->libraryID,1);
			$this->assertSame($before,Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID));
		}
		finally { Z_CONFIG::$READ_ONLY = $readOnly; }
		Zotero_LibraryEmbeddingModels::request($this->libraryID,1);
		$this->assertNotSame($before,Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID));
	}

	public function testSourcePagesBoundCandidatesBeforeFilteringAndPreserveUpperVersion() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		$this->addItem('WXYZ2345');
		$body = (object) ['sinceVersion'=>0,'maxItems'=>100,'scanLimit'=>1,'regularItems'=>true,'maxResponseBytes'=>4194304];
		$first = Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
		$this->assertSame(1,$first['scanned']); $this->assertSame([],$first['items']);
		$this->assertSame([10,(string) $this->itemID],$first['nextCursor']);
		$body->upperVersion=$first['upperVersion']; $body->after=$first['nextCursor'];
		$this->edit('title','Changed after the captured upper bound');
		$live = Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,(object)['sinceVersion'=>10,
			'upperVersion'=>11,'maxItems'=>1,'scanLimit'=>1,'regularItems'=>true,'maxResponseBytes'=>4194304]);
		$this->assertSame(['ABCD2345'],array_column($live['items'],'itemKey'));
		$this->assertSame(10,$live['sinceVersion']);
		$this->assertFalse($live['canConfirm']);
		$second = Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body);
		$this->assertSame(10,$second['upperVersion']); $this->assertSame(['WXYZ2345'],array_column($second['items'],'itemKey'));
		$this->assertNull($second['nextCursor']);
		$proof = (object)['sinceVersion'=>0,'upperVersion'=>10,'final'=>true,
			'itemIDs'=>array_column(array_column($second['items'],'position'),1)];
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[],$proof,$confirmed);
		$this->assertFalse($confirmed);
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[(object)['itemKey'=>'WXYZ2345','itemVersion'=>10,'inputHash'=>hash('sha256',''),'vector'=>null]],$proof,$confirmed);
		$this->assertTrue($confirmed);
		$body->sinceVersion=10; $body->upperVersion=11; unset($body->after);
		$this->assertSame(['ABCD2345'],array_column(Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,1,$body)['items'],'itemKey'));
	}

	public function testPendingDiscoveryBoundsTheBatchAndRejectsMetadataRanges() {
		$body = ['pendingAttachments'=>true,'limit'=>100];
		Zotero_ItemEmbeddings::validateDiscoveryRequest((object)$body);
		foreach ([['sinceVersion'=>0],['itemKeys'=>['ABCD2345']],['pendingAttachments'=>false],['afterItemID'=>-1],
				['afterItemID'=>'0'],['afterItemID'=>'18446744073709551616'],['limit'=>0],['limit'=>101],
				['maxResponseBytes'=>1023]] as $invalid) {
			try {
				Zotero_ItemEmbeddings::validateDiscoveryRequest((object)($invalid+$body));
				$this->fail('Invalid pending discovery request accepted');
			}
			catch (HTTPException $e) { $this->assertSame(400, $e->getCode()); }
		}
	}

	public function testSourceHintsOnlyRequestDefinedModels() {
		$aws = Z_Core::$AWS;
		$mock = new \Aws\MockHandler(); $mock->append(new \Aws\Result(['MessageId'=>'source-hint'])); $mock->append(new \Aws\Result(['MessageId'=>'second-model'])); $mock->append(new \Aws\Result(['MessageId'=>'remaining-model'])); $sent = [];
		setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],
			'handler'=>function ($command,$request) use ($mock,&$sent) { $sent[]=json_decode($command['MessageBody'],true); return $mock($command,$request); }]));
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,2,NOW())',$this->libraryID, $this->shardID);
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,99,NOW())',$this->libraryID, $this->shardID);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=REPEAT(?,32),indexLastDemand=NOW() WHERE libraryID=? AND modelVersion=1', ['a',$this->libraryID], $this->shardID);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexCacheID=REPEAT(?,32) WHERE libraryID=? AND modelVersion IN (2,99)', ['b',$this->libraryID], $this->shardID);
		try {
			Zotero_LibraryEmbeddingModels::sourceChanged($this->libraryID,10,11);
			$this->assertSame([1,2],array_column($sent,'modelVersion'));
			$this->assertSame([10, 10], array_column($sent, 'sinceVersion'));
			$this->assertSame([11, 11], array_column($sent, 'upperVersion'));
			unset(Z_CONFIG::$EMBEDDING_MODELS[2]);
			Zotero_LibraryEmbeddingModels::sourceChanged($this->libraryID,10,11);
			$this->assertSame([1,2,1],array_column($sent,'modelVersion'));
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testLeaseExpiryAndGraceIgnoreSourceActivity() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',[time()-intdiv(Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS,2),$this->libraryID], $this->shardID);
		$clock=Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID);
		$item=Zotero_Items::get($this->libraryID,$this->itemID);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID); $item->updateVersion($this->userID); Zotero_DB::commit();
		$rows = Zotero_LibraryEmbeddingModels::rows($this->libraryID, $this->shardID);
		$this->assertFalse(Zotero_LibraryEmbeddingModels::searchActive($rows, $rows[1]));
		$this->assertSame($clock,Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID));
		$this->assertSame(0,Zotero_LibraryEmbeddingModels::purge($this->shardID,[$this->libraryID-1,0],1)['deleted']);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',[time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-1,$this->libraryID], $this->shardID);
		$clock=Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID);
		$this->assertSame(1,Zotero_LibraryEmbeddingModels::purge($this->shardID,[$this->libraryID-1,0],2)['deleted']); $this->assertFalse($this->row());
		$this->assertFalse(Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID));
	}

	// Purge retains demand between batches so a renewed request can stop deletion.
	public function testPurgeBoundsRowsAndPreservesPublicationAndLeaseClocks() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate(),$this->addItem('WXYZ2345')]);
		$page = $this->work($this->libraryID);
		$proof = (object)['sinceVersion'=>0,'upperVersion'=>10,'final'=>true,'itemIDs'=>[]];
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[],$proof,$confirmed);
		$this->assertTrue($confirmed);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',[time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-10,$this->libraryID], $this->shardID);
		$clock = Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID);
		$after = [$this->libraryID-1,0];
		$first = Zotero_LibraryEmbeddingModels::purge($this->shardID,$after,1);
		$this->assertNull(Zotero_LibraryEmbeddingModels::rows($this->libraryID,$this->shardID)[1]['coveredLibraryVersion']);
		$this->assertSame(['deleted'=>1,'after'=>[$this->libraryID,0]],$first);
		$this->assertSame(1,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemEmbeddings WHERE libraryID=?',$this->libraryID,$this->shardID));
		$this->assertSame(1,Zotero_LibraryEmbeddingModels::purge($this->shardID,$after,1)['deleted']);
		$this->assertSame($clock,Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID));
		$last = Zotero_LibraryEmbeddingModels::purge($this->shardID,$after,1)['after'];
		$this->assertNull(Zotero_LibraryEmbeddingModels::purge($this->shardID,$last,1)['after']);
		$this->assertSame(2,(int)Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shardID));
		$this->assertFalse(Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID));
	}

	public function testRenewalAfterPartialPurgeStartsAFreshBackfill() {
		$library = $this->libraryID;
		$shard = $this->shardID;
		$proof = (object)['sinceVersion'=>0,'upperVersion'=>10,'final'=>true,'itemIDs'=>[(string)$this->itemID]];
		Zotero_ItemEmbeddings::importItems($library,1,[$this->candidate()],$proof,$confirmed);
		$this->assertTrue($confirmed);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL WHERE libraryID=?',$library,$shard);
		Zotero_LibraryEmbeddingModels::purge($shard,[$library-1,0],1);
		$row = Zotero_LibraryEmbeddingModels::rows($library,$shard)[1];
		$this->assertNull($row['coveredLibraryVersion']);
		$this->requestModel($library);
		$this->assertSame(TEST_BACKFILL_QUEUE_URL, Zotero_LibraryEmbeddingModels::generationQueue(Zotero_LibraryEmbeddingModels::rows($library,$shard)[1]));
	}

	public function testExpiredModelPurgesIndependentlyAndRenewalProtectsResults() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,2,NOW())',$this->libraryID, $this->shardID);
		$second=$this->candidate(); $second->vector=[1,0,0];
		Zotero_ItemEmbeddings::importItems($this->libraryID,2,[$second]);
		$old=time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-10;
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=? AND modelVersion=1',[$old,$this->libraryID], $this->shardID);
		$this->assertSame(['status'=>'discarded'],$this->work($this->libraryID));
		$this->requestModel($this->libraryID);
		$this->assertSame(0,Zotero_LibraryEmbeddingModels::purge($this->shardID,[$this->libraryID-1,0],1)['deleted']);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=? AND modelVersion=1',[$old,$this->libraryID], $this->shardID);
		$this->assertSame(1,Zotero_LibraryEmbeddingModels::purge($this->shardID,[$this->libraryID-1,0],1)['deleted']);
		$this->assertFalse($this->row());
		$this->assertSame([2],array_map('intval',Zotero_DB::columnQuery('SELECT modelVersion FROM itemEmbeddings WHERE libraryID=?',$this->libraryID,$this->shardID)));
		$this->assertSame(2,(int) Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shardID));
	}

	public function testStaleAndExpiredCandidatesNeverPublish() {
		$candidate = $this->candidate();
		$this->edit('title', 'New solar energy study');
		$result = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$candidate]);
		$this->assertNull($result);
		$this->assertFalse($this->row());
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',[time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-1,$this->libraryID], $this->shardID);
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]));
		$this->assertFalse(Zotero_DB::transactionInProgress());
	}

	// Ordinary saves must still mark retained vectors for recheck when model configuration is unavailable.
	public function testUnknownContractsInvalidateWithoutBlockingSourceWrites() {
		$models = Z_CONFIG::$EMBEDDING_MODELS;
		$invalid = $models;
		$invalid[1]['dimensions'] = 0;
		try {
			foreach ([[], null, $invalid] as $i => $definitions) {
				Z_CONFIG::$EMBEDDING_MODELS = $models;
				Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
				$this->assertNotFalse($this->row());
				Z_CONFIG::$EMBEDDING_MODELS = $definitions;
				$this->edit('date', (string)(2020 + $i));
				$this->assertNull($this->row()['checkedItemVersion']);
			}
		}
		finally { Z_CONFIG::$EMBEDDING_MODELS = $models; }
	}

	// Type and content edits invalidate results; trash changes preserve them and only affect search visibility.
	public function testTitleAliasesTypeAndTrashThroughRealSaves() {
		Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
		foreach (['case'=>'caseName','statute'=>'nameOfAct','email'=>'subject'] as $type=>$field) {
			$this->edit('itemTypeID', Zotero_ItemTypes::getID($type));
			$this->assertFalse($this->row());
			$this->edit($field, 'Mapped title'); $this->edit('abstractNote', '');
			$this->assertSame('Mapped title', $this->work($this->libraryID,1)['items'][0]['data'][$field]);
			Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]);
			$this->edit($field, 'Edited title'); $this->assertNull($this->row()['checkedItemVersion']);
			$replacement=$this->candidate(); $replacement->expectedPublicationVersion=(int)$this->row()['embeddingsVersion'];
			Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$replacement]);
		}
		$publication=(int)$this->row()['embeddingsVersion'];
		$item = Zotero_Items::get($this->libraryID,$this->itemID);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item->deleted=true; $item->save(); Zotero_DB::commit();
		$this->assertSame($publication,(int)$this->row()['embeddingsVersion']);
		$hit=['kind'=>'item','libraryID'=>$this->libraryID,'modelVersion'=>1,'itemKey'=>'ABCD2345',
			'publicationVersion'=>$publication,'text'=>'Edited title'];
		$this->assertSame([], $this->work($this->libraryID, 1)['items']);
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate()]));
		$this->assertCount(1,$this->changes()['items']);
		$this->assertSame([],Zotero_SemanticSearch::validateHits($this->libraryID,1,[$hit]));
		// Content edited while trashed still needs a fresh result, which can be published immediately.
		$this->edit('subject','Changed in trash');
		$this->assertNull($this->row()['checkedItemVersion']);
		$this->assertSame('ABCD2345',$this->work($this->libraryID,1)['items'][0]['itemKey']);
		$replacement=$this->candidate(); $replacement->expectedPublicationVersion=$publication;
		$this->assertIsInt(Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$replacement]));
		$publication=(int)$this->row()['embeddingsVersion'];
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item->deleted=false; $item->save(); Zotero_DB::commit();
		$this->assertSame($publication,(int)$this->row()['embeddingsVersion']);
		$hit['publicationVersion']=$publication;
		$this->assertCount(1,Zotero_SemanticSearch::validateHits($this->libraryID,1,[$hit]));
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$item->deleted=true; $item->setField('subject','Edited while moving to trash'); $item->save(); Zotero_DB::commit();
		$this->assertNull($this->row()['checkedItemVersion']);
	}

	// Field edits invalidate every model, including fields only used by full-text search.
	public function testOrdinaryItemDataAndFieldInvalidation() {
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,2,NOW())', $this->libraryID, $this->shardID);
		$this->edit('shortTitle', 'Short title');
		$data = $this->work($this->libraryID, 2)['items'][0]['data'];
		$this->assertSame('Short title',$data['shortTitle']);
		$this->assertSame('Solar energy storage',$data['title']);
		$second = $this->candidate(); Zotero_ItemEmbeddings::importItems($this->libraryID, 2, [$second]);
		$published = $this->changes(['modelVersion'=>2])['items'][0];
		$this->assertArrayNotHasKey('inputHash', $published);
		Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$this->candidate()]);
		$this->edit('date', '2020');
		$this->assertSame(0, (int) Zotero_DB::valueQuery('SELECT COUNT(checkedItemVersion) FROM itemEmbeddings WHERE itemID=?', $this->itemID, $this->shardID));
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID, 2, [$second]));
		$data = $this->work($this->libraryID, 2)['items'][0]['data'];
		$this->assertSame('Short title',$data['shortTitle']);
		$this->assertSame('Solar energy storage',$data['title']);
		$replacement=$this->candidate(); $replacement->expectedPublicationVersion=$published['embeddingsVersion'];
		Zotero_ItemEmbeddings::importItems($this->libraryID, 2, [$replacement]);
		$this->assertCount(1, $this->changes(['modelVersion'=>2, 'sinceEmbeddingsVersion'=>$published['embeddingsVersion']])['items']);
	}

	// Collection/tag version bumps preserve results, whether the source transaction commits or rolls back.
	public function testBulkVersionChangesPreserveAllModels() {
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,2,NOW())', $this->libraryID, $this->shardID);
		foreach ([1,2] as $model) Zotero_ItemEmbeddings::importItems($this->libraryID, $model, [$this->candidate()]);
		$item = Zotero_Items::get($this->libraryID, $this->itemID);
		foreach ([false,true] as $commit) {
			Zotero_DB::beginTransaction();
			Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			Zotero_Items::updateVersions([$item], $this->userID);
			$this->assertNotFalse($this->row());
			if ($commit) Zotero_DB::commit();
			else Zotero_DB::rollback();
			$this->assertSame(2, (int) Zotero_DB::valueQuery(
				'SELECT COUNT(checkedItemVersion) FROM itemEmbeddings WHERE itemID=?', $this->itemID, $this->shardID));
			$item->reload();
		}
		$this->assertSame(2, (int) Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?', $this->libraryID, $this->shardID));
		$this->assertSame([], $this->work($this->libraryID)['items']);
	}

	public function testOrganizationAndTimestampEditsPreserveAllModels() {
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,2,NOW())', $this->libraryID, $this->shardID);
		foreach ([1,2] as $model) Zotero_ItemEmbeddings::importItems($this->libraryID,$model,[$this->candidate()]);
		$collection = new Zotero_Collection;
		$collection->libraryID = $this->libraryID;
		$collection->name = 'Energy';
		$collection->save();
		$item = Zotero_Items::get($this->libraryID,$this->itemID);
		$published = $this->changes();
		$edits = [
			fn() => $item->setCollections([$collection->key]),
			fn() => $item->setTags(['energy']),
			fn() => $item->setRelations((object)['owl:sameAs'=>'https://example.org/study']),
			fn() => $item->setField('dateAdded','2020-01-01 00:00:00'),
			fn() => $item->setField('dateModified','2020-01-02 00:00:00')
		];
		foreach ($edits as $edit) {
			Zotero_DB::beginTransaction();
			Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			$edit(); $item->save(); Zotero_DB::commit();
			$this->assertSame(2,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemEmbeddings WHERE itemID=?',$this->itemID,$this->shardID));
			$this->assertSame($published,$this->changes());
			$this->assertSame([],$this->work($this->libraryID)['items']);
		}
	}

	public function testCreatorEditsInvalidateAllModelsWithoutActiveDemand() {
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,2,NOW())', $this->libraryID, $this->shardID);
		foreach ([1,2] as $model) Zotero_ItemEmbeddings::importItems($this->libraryID,$model,[$this->candidate()]);
		Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shardID);
		Zotero_DB::beginTransaction();
		Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
		$creator = new Zotero_Creator;
		$creator->libraryID = $this->libraryID;
		$creator->firstName = 'Ada';
		$creator->lastName = 'Lovelace';
		$item = Zotero_Items::get($this->libraryID,$this->itemID);
		$item->setCreator(0,$creator,1);
		$item->save(); Zotero_DB::commit();
		$this->assertSame(0,(int)Zotero_DB::valueQuery('SELECT COUNT(checkedItemVersion) FROM itemEmbeddings WHERE itemID=?',$this->itemID,$this->shardID));
	}

	public function testMissingContractBackfillAndSameVersionReprocessing() {
		Zotero_DB::query('DELETE FROM itemData WHERE itemID=?', $this->itemID, $this->shardID);
		$empty = $this->work($this->libraryID, 1, true)['items'][0]['data'];
		$this->assertSame('',$empty['title']);
		$this->seedFields();
		Zotero_DB::query('INSERT INTO itemEmbeddings (itemID,libraryID,modelVersion,embeddingsVersion,inputHash,checkedItemVersion,vector) '
			. "VALUES (?,?,2,1,?,10,?)", [$this->itemID, $this->libraryID, hash('sha256','fixture text',true), pack('g*', 0, 1, 0)], $this->shardID);
		Zotero_DB::query('UPDATE shardLibraries SET embeddingsVersion=1 WHERE libraryID=?', $this->libraryID, $this->shardID);
		$page = $this->work($this->libraryID, 1, true);
		$this->assertCount(1, $page['items']);
		$this->assertArrayNotHasKey('expectedPublicationVersion', $page['items'][0]);
		$candidate = $this->candidate();
		$this->assertIsInt(Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$candidate]));
		$this->assertSame([], $this->work($this->libraryID, 1, true)['items']);
		$candidate->vector = [0, 0, 1];
		// Same-version reprocessing compares the existing row, not an unrelated newer library head.
		$other = $this->addItem('WXYZ2345');
		$this->assertSame(3, Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$other]));
		$candidate->expectedPublicationVersion = 2;
		$replacement = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$candidate]);
		$this->assertSame(4, $replacement);
		$this->assertSame(pack('g*', 0, 0, 1), $this->row()['vector']);
		$late = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$candidate]);
		$this->assertNull($late);
		$this->assertSame(4, $this->changes()['embeddingsVersion']);
		// A purged publication must not be recreated by a delayed replacement.
		$candidate->expectedPublicationVersion = 4;
		Zotero_DB::query("DELETE FROM itemEmbeddings WHERE itemID=? AND modelVersion=1", $this->itemID, $this->shardID);
		$late = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$candidate]);
		$this->assertNull($late);
		$this->assertSame(4, $this->changes()['embeddingsVersion']);
		$this->assertFalse($this->row());
	}

	public function testMalformedBatchCannotPartiallyPublish() {
		foreach ([[PHP_FLOAT_MAX,0,0],[PHP_FLOAT_MIN,0,0],[0,0,0],['1',0,0]] as $vector) {
			$candidate=$this->candidate(); $candidate->vector=$vector;
			try { Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$candidate]); $this->fail('Invalid float32 vector must be rejected'); }
			catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		}
		$second = $this->candidate();
		try {
			Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$this->candidate(), $second]);
			$this->fail('Duplicate item/model pairs must be rejected');
		}
		catch (HTTPException $e) {
			$this->assertSame(400, $e->getCode());
		}
		$this->assertFalse($this->row());
	}

	private function groupLibrary($member = true) {
		$libraryID = Zotero_Libraries::add('group', $this->shardID);
		$this->ownedLibraries[] = $libraryID;
		Zotero_DB::query("INSERT INTO `groups` (libraryID,name,type,description,url) VALUES (?,'Semantic test','PublicOpen','','')", $libraryID);
		$groupID = (int) Zotero_DB::valueQuery('SELECT groupID FROM `groups` WHERE libraryID=?', $libraryID);
		$this->groupIDs[] = $groupID;
		if ($member) Zotero_DB::query("INSERT INTO groupUsers (groupID,userID,role) VALUES (?,?,'member')", [$groupID, $this->userID]);
		Zotero_DB::query('UPDATE items SET libraryID=? WHERE itemID=?', [$libraryID, $this->itemID], $this->shardID);
		Zotero_DB::query('UPDATE shardLibraries SET version=10 WHERE libraryID=?',$libraryID,$this->shardID);
		return [$libraryID, $groupID];
	}

	public function testGroupRegistrationOutlivesItsRequester() {
		[$libraryID,$groupID] = $this->groupLibrary();
		require 'include/config.inc.php';
		Zotero_DB::query("INSERT INTO groupUsers (groupID,userID,role) VALUES (?,?,'owner')", [$groupID,$config['userID']]);
		$this->requestModel($libraryID);
		Zotero_DB::query('DELETE FROM groupUsers WHERE groupID=? AND userID=?',[$groupID,$this->userID]);
		$this->assertCount(1,$this->work($libraryID,1)['items']);
		$this->assertIsInt(Zotero_ItemEmbeddings::importItems($libraryID,1,[$this->candidate()]));
	}

	public function testSdtUsesOriginalPublicClosedFilePolicy() {
		[$library,$group]=$this->groupLibrary(false);
		require 'include/config.inc.php';
		Zotero_DB::query("INSERT INTO groupUsers (groupID,userID,role) VALUES (?,?,'owner')",[$group,$config['userID']]);
		Zotero_DB::query("UPDATE `groups` SET type='PublicClosed',libraryReading='all' WHERE groupID=?",$group);
		$permissions=new Zotero_Permissions($this->userID);
		$this->assertTrue($permissions->canAccess($library,'library'));
		$this->assertFalse($permissions->canAccess($library,'files'));
		$this->assertTrue($permissions->canAccessObject(Zotero_Items::get($library,$this->itemID)));
		require_once 'mvc/Controller.inc.php';
		require_once __DIR__.'/../../../controllers/SdtController.php';
		$controller=new class($library,$permissions) extends SdtController {
			public function __construct($libraryID,$permissions) {
				$this->objectLibraryID=$libraryID;
				$this->objectKey='ABCD2345';
				$this->permissions=$permissions;
			}
		};
		$this->expectException(HTTPException::class); $this->expectExceptionCode(404);
		$controller->download();
	}

	public function testIntegerTargetUsesSharedDefinition() {
		foreach (['1', 0, -1, 4294967296] as $version) {
			try {
				$this->work($this->libraryID, $version, true);
				$this->fail('JSON processing context must use a positive uint32 modelVersion');
			}
			catch (HTTPException $e) { $this->assertSame(400, $e->getCode()); }
		}
	}

	// One transaction assigns distinct versions; replay and cache deletion preserve the head.
	public function testBatchAllocatesDistinctPublicationsAndReplayPreservesHead() {
		$reply = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$this->candidate(), $this->addItem('WXYZ2345')]);
		$this->assertSame(2, $reply);
		$this->assertSame([1, 2], array_map('intval', Zotero_DB::columnQuery('SELECT embeddingsVersion FROM itemEmbeddings WHERE libraryID=? ORDER BY embeddingsVersion', $this->libraryID, $this->shardID)));
		$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$this->candidate()]));
		Zotero_DB::query('DELETE FROM itemEmbeddings WHERE libraryID=?', $this->libraryID, $this->shardID);
		$this->assertSame(3, Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$this->candidate()]));
	}

	public function testMixedImportPublishesOnlyAcceptedItemsAtDistinctVersions() {
		$replacement = $this->candidate();
		$replay = $this->addItem('WXYZ2345');
		Zotero_ItemEmbeddings::importItems($this->libraryID, 1, [$replacement,$replay]);
		$fresh = $this->addItem('23456789');
		$stale = $this->addItem('JKLM2345');
		$stale->itemVersion--;
		$replacement->expectedPublicationVersion = 1;
		$batch = [$stale,$fresh,$replay,$replacement];
		$result = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, $batch);
		$this->assertSame(4, $result);
		$this->assertSame(['23456789'=>3,'ABCD2345'=>4,'WXYZ2345'=>2], array_map('intval',
			array_column(Zotero_DB::query('SELECT I.`key`,E.embeddingsVersion FROM itemEmbeddings E JOIN items I USING (itemID) WHERE E.libraryID=? ORDER BY I.`key`', $this->libraryID, $this->shardID), 'embeddingsVersion', 'key')));
		$result = Zotero_ItemEmbeddings::importItems($this->libraryID, 1, $batch);
		$this->assertNull($result);
		$this->assertSame(4, $this->changes()['embeddingsVersion']);
	}

	public function testPublicationOverflowRollsBackTheEntireImport() {
		$second=$this->addItem('WXYZ2345');
		Zotero_DB::query('UPDATE shardLibraries SET embeddingsVersion=4294967294 WHERE libraryID=?',$this->libraryID,$this->shardID);
		try {
			Zotero_ItemEmbeddings::importItems($this->libraryID,1,[$this->candidate(),$second]);
			$this->fail('The entire import must fit the publication counter');
		}
		catch (RuntimeException $e) { $this->assertSame('Cannot advance embeddings publication version',$e->getMessage()); }
		$this->assertFalse(Zotero_DB::transactionInProgress());
		$this->assertSame(0,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemEmbeddings WHERE libraryID=?',$this->libraryID,$this->shardID));
		$this->assertSame(4294967294,(int)Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shardID));
	}

	private function work($libraryID, $modelVersion = 1, $regular = true) {
		return Zotero_ItemEmbeddings::getItemsToProcess($libraryID,$modelVersion,(object)['sinceVersion'=>0,'maxItems'=>100,'scanLimit'=>100,'regularItems'=>$regular,
			'maxResponseBytes'=>4194304]);
	}

}
