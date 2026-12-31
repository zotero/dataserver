<?
/*
    ***** BEGIN LICENSE BLOCK *****
    
    This file is part of the Zotero Data Server.
    
    Copyright © 2010 Center for History and New Media
                     George Mason University, Fairfax, Virginia, USA
                     http://zotero.org
    
    This program is free software: you can redistribute it and/or modify
    it under the terms of the GNU Affero General Public License as published by
    the Free Software Foundation, either version 3 of the License, or
    (at your option) any later version.
    
    This program is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU Affero General Public License for more details.
    
    You should have received a copy of the GNU Affero General Public License
    along with this program.  If not, see <http://www.gnu.org/licenses/>.
    
    ***** END LICENSE BLOCK *****
*/

class Zotero_Item extends Zotero_DataObject {
	protected $objectType = 'item';
	protected $dataTypesExtended = [
		'itemData',
		'note',
		'creators',
		'childItems',
		'tags',
		'collections',
		'relations'
	];
	
	protected $_itemTypeID;
	protected $_dateAdded;
	protected $_dateModified;
	protected $_serverDateModified;
	
	private $itemData = array();
	private $creators = array();
	private $creatorSummary;
	
	private $sourceItem;
	private $noteTitle = null;
	private $noteText = null;
	private $noteTextSanitized = null;
	
	private $inPublications = null;
	
	private $attachmentData = array(
		'linkMode' => null,
		'mimeType' => null,
		'charset' => null,
		'path' => null,
		'filename' => null,
		'storageModTime' => null,
		'storageHash' => null,
		'lastRead' => null,
	);
	
	private $annotationData = [
		'type' => null,
		'authorName' => null,
		'text' => null,
		'comment' => null,
		'color' => null,
		'pageLabel' => null,
		'sortIndex' => null,
		'position' => null
	];
	private $annotationTitle = null;
	
	// Columns to load for tables used with getDBRow()
	private static $dbRowColumns = [
		// linkMode is an ENUM, so subtract 1 to get a 0-indexed number, which MySQL returns as a float
		'itemAttachments' => "itemID, sourceItemID, linkMode - 1 AS linkMode, mimeType, charsetID, "
			. "path, storageModTime, storageHash, lastRead",
		'itemAnnotations' => "itemID, parentItemID, type, authorName, text, comment, color, "
			. "pageLabel, sortIndex, position",
		'groupItems' => "itemID, createdByUserID, lastModifiedByUserID"
	];

	// Rows from itemAttachments, itemAnnotations, and groupItems, by table name
	private $dbRows = [];
	
	// Set by setPreloadedData()
	private $bestAttachment = null;
	private $storageFile = null;
	private $tagIDs = null;
	
	// Track where data was loaded from for cache mismatch debugging
	private $dataSources = [];

	private $numNotes;
	private $numAttachments;
	private $numAnnotations;
	
	protected $collections = [];
	protected $tags = [];
	
	public function __construct($itemTypeOrID=false) {
		parent::__construct();
		
		if ($itemTypeOrID) {
			$this->setField("itemTypeID", Zotero_ItemTypes::getID($itemTypeOrID));
		}
	}
	
	
	public function __get($field) {
		// Inline libraryID, id, and key for performance
		if ($field == 'libraryID') {
			return $this->_libraryID;
		}
		if ($field == 'id') {
			if (!$this->_id && $this->_key && !$this->loaded['primaryData']) {
				$this->loadPrimaryData();
			}
			return $this->_id;
		}
		if ($field == 'key') {
			if (!$this->_key && $this->_id && !$this->loaded['primaryData']) {
				$this->loadPrimaryData();
			}
			return $this->_key;
		}
		
		if (Zotero_Items::isPrimaryField($field)) {
			if (!property_exists('Zotero_Item', "_$field")) {
				throw new Exception("Zotero_Item property '$field' doesn't exist");
			}
			return $this->getField($field);
		}
		
		switch ($field) {
			case 'libraryKey':
				return $this->libraryID . "/" . $this->key;
			
			case 'creatorSummary':
				return $this->getCreatorSummary();
				
			case 'inPublications':
				return $this->getPublications();
			
			case 'createdByUserID':
				return $this->getCreatedByUserID();
			
			case 'lastModifiedByUserID':
				return $this->getLastModifiedByUserID();
			
			case 'attachmentLinkMode':
				return $this->getAttachmentLinkMode();
				
			case 'attachmentContentType':
				return $this->getAttachmentMIMEType();
			
			// Deprecated
			case 'attachmentMIMEType':
				return $this->getAttachmentMIMEType();
				
			case 'attachmentCharset':
				return $this->getAttachmentCharset();
			
			case 'attachmentFilename':
				return $this->getAttachmentFilename();
			
			case 'attachmentPath':
			case 'attachmentStorageModTime':
			case 'attachmentStorageHash':
			case 'attachmentLastRead':
				// Strip 'attachment'
				$field = substr($field, 10);
				$field[0] = strtolower($field[0]);
				return $this->getAttachmentField($field);
			
			case 'annotationType':
			case 'annotationAuthorName':
			case 'annotationText':
			case 'annotationComment':
			case 'annotationColor':
			case 'annotationPageLabel':
			case 'annotationSortIndex':
			case 'annotationPosition':
				// Strip 'annotation'
				$field = substr($field, 10);
				$field[0] = strtolower($field[0]);
				return $this->getAnnotationField($field);
			
			case 'relatedItems':
				return $this->getRelatedItems();
			
			case 'etag':
				return $this->getETag();
			
			default:
				return parent::__get($field);
		}
		
		throw new Exception("'$field' is not a primary or attachment field");
	}
	
	
	public function __set($field, $val) {
		//Z_Core::debug("Setting field $field to '$val'");
		
		if ($field == 'id' || Zotero_Items::isPrimaryField($field)) {
			if (!property_exists('Zotero_Item', "_$field")) {
				throw new Exception("'$field' is not a valid Zotero_Item property");
			}
			return $this->setField($field, $val);
		}
		
		switch ($field) {
			case 'deleted':
				return $this->setDeleted($val);
			
			case 'inPublications':
				return $this->setPublications($val);
			
			case 'attachmentLinkMode':
			case 'attachmentCharset':
			case 'attachmentStorageModTime':
			case 'attachmentStorageHash':
			case 'attachmentPath':
			case 'attachmentFilename':
			case 'attachmentLastRead':
				$field = substr($field, 10);
				$field[0] = strtolower($field[0]);
				return $this->setAttachmentField($field, $val);
			
			case 'attachmentContentType':
			// Deprecated
			case 'attachmentMIMEType':
				return $this->setAttachmentField('mimeType', $val);
			
			case 'annotationType':
			case 'annotationAuthorName':
			case 'annotationText':
			case 'annotationComment':
			case 'annotationColor':
			case 'annotationPageLabel':
			case 'annotationSortIndex':
			case 'annotationPosition':
				$field = substr($field, 10);
				$field[0] = strtolower($field[0]);
				return $this->setAnnotationField($field, $val);
			
			case 'relatedItems':
				return $this->setRelatedItems($val);
		}
		
		throw new Exception("'$field' is not a valid Zotero_Item property");
	}
	
	
	public function getField($field, $unformatted=false, $includeBaseMapped=false, $skipValidation=false) {
		//Z_Core::debug("Requesting field '$field' for item $this->id", 4);
		
		if (($this->_id || $this->_key) && !$this->loaded['primaryData']) {
			$this->loadPrimaryData();
		}
		
		if ($field == 'id' || Zotero_Items::isPrimaryField($field)) {
			//Z_Core::debug("Returning '" . $this->{"_$field"} . "' for field $field", 4);
			return $this->{"_$field"};
		}
		
		if ($this->isNote()) {
			switch ($field) {
				case 'title':
					return $this->getNoteTitle();
				
				default:
					return '';
			}
		}
		else if ($this->isAnnotation()) {
			switch ($field) {
				case 'title':
					return $this->getAnnotationTitle();
			}
		}
		
		if ($includeBaseMapped) {
			$fieldID = Zotero_ItemFields::getFieldIDFromTypeAndBase(
				$this->itemTypeID, $field
			);
		}
		
		if (empty($fieldID)) {
			$fieldID = Zotero_ItemFields::getID($field);
		}
		
		// If field is not valid for this (non-custom) type, return empty string
		if (!Zotero_ItemTypes::isCustomType($this->itemTypeID)
				&& !Zotero_ItemFields::isCustomField($fieldID)
				&& !array_key_exists($fieldID, $this->itemData)) {
			$msg = "Field '$field' doesn't exist for item $this->libraryID/$this->key of type {$this->itemTypeID}";
			if (!$skipValidation) {
				throw new Exception($msg);
			}
			Z_Core::debug($msg . " -- returning ''", 4);
			return '';
		}
		
		if ($this->id && is_null($this->itemData[$fieldID]) && !$this->loaded['itemData']) {
			$this->loadItemData();
		}
		
		$value = ($this->itemData[$fieldID] !== false && $this->itemData[$fieldID] !== null)
			? $this->itemData[$fieldID] : '';
		
        if (!$unformatted) {
			// Multipart date fields
			if (Zotero_ItemFields::isDate($fieldID)) {
				$value = Zotero_Date::multipartToStr($value);
			}
		}
		
		//Z_Core::debug("Returning '$value' for field $field", 4);
		return $value;
	}
	
	
	public function getDisplayTitle($includeAuthorAndDate=false) {
		$title = $this->getField('title', false, true);
		$itemTypeID = $this->itemTypeID;
		
		$itemTypeLetter = Zotero_ItemTypes::getID('letter');
		$itemTypeInterview = Zotero_ItemTypes::getID('interview');
		$itemTypeCase = Zotero_ItemTypes::getID('case');
		
		$creatorTypeAuthor = Zotero_CreatorTypes::getID('author');
		$creatorTypeRecipient = Zotero_CreatorTypes::getID('recipient');
		$creatorTypeInterviewer = Zotero_CreatorTypes::getID('interviewer');
		$creatorTypeInterviewee = Zotero_CreatorTypes::getID('interviewee');
		
		// 'letter' or 'interview'
		if (!$title && ($itemTypeID == $itemTypeLetter || $itemTypeID == $itemTypeInterview)) {
			$creators = $this->getCreators();
			$authors = array();
			$participants = array();
			if ($creators) {
				foreach ($creators as $creator) {
					if (($itemTypeID == $itemTypeLetter && $creator['creatorTypeID'] == $creatorTypeRecipient) ||
							($itemTypeID == $itemTypeInterview && $creator['creatorTypeID'] == $creatorTypeInterviewer)) {
						$participants[] = $creator;
					}
					else if (($itemTypeID == $itemTypeLetter && $creator['creatorTypeID'] == $creatorTypeAuthor) ||
							($itemTypeID == $itemTypeInterview && $creator['creatorTypeID'] == $creatorTypeInterviewee)) {
						$authors[] = $creator;
					}
				}
			}
			
			$strParts = array();
			
			if ($includeAuthorAndDate) {
				$names = array();
				foreach($authors as $author) {
					$names[] = $author['ref']->lastName;
				}
				
				// TODO: Use same logic as getFirstCreatorSQL() (including "et al.")
				if ($names) {
					// TODO: was localeJoin() in client
					$strParts[] = implode(', ', $names);
				}
			}
			
			if ($participants) {
				$names = array();
				foreach ($participants as $participant) {
					$names[] = $participant['ref']->lastName;
				}
				switch (sizeOf($names)) {
					case 1:
						//$str = 'oneParticipant';
						$nameStr = $names[0];
						break;
						
					case 2:
						//$str = 'twoParticipants';
						$nameStr = "{$names[0]} and {$names[1]}";
						break;
						
					case 3:
						//$str = 'threeParticipants';
						$nameStr = "{$names[0]}, {$names[1]}, and {$names[2]}";
						break;
						
					default:
						//$str = 'manyParticipants';
						$nameStr = "{$names[0]} et al.";
				}
				
				/*
				pane.items.letter.oneParticipant		= Letter to %S
				pane.items.letter.twoParticipants		= Letter to %S and %S
				pane.items.letter.threeParticipants	= Letter to %S, %S, and %S
				pane.items.letter.manyParticipants		= Letter to %S et al.
				pane.items.interview.oneParticipant	= Interview by %S
				pane.items.interview.twoParticipants	= Interview by %S and %S
				pane.items.interview.threeParticipants	= Interview by %S, %S, and %S
				pane.items.interview.manyParticipants	= Interview by %S et al.
				*/
				
				//$strParts[] = Zotero.getString('pane.items.' + itemTypeName + '.' + str, names);
				
				$loc = Zotero_ItemTypes::getLocalizedString($itemTypeID);
				// Letter
				if ($itemTypeID == $itemTypeLetter) {
					$loc .= ' to ';
				}
				// Interview
				else {
					$loc .= ' by ';
				}
				$strParts[] = $loc . $nameStr;
				
			}
			else {
				$strParts[] = Zotero_ItemTypes::getLocalizedString($itemTypeID);
			}
			
			if ($includeAuthorAndDate) {
				$d = $this->getField('date');
				if ($d) {
					$strParts[] = $d;
				}
			}
			
			$title = '[';
			$title .= join('; ', $strParts);
			$title .= ']';
		}
		// 'case'
		else if ($itemTypeID == $itemTypeCase) {
			if ($title) {
				$reporter = $this->getField('reporter');
				if ($reporter) {
					$title = $title . ' (' . $reporter . ')';
				}
			}
			else { // civil law cases have only shortTitle as case name
				$strParts = array();
				$caseinfo = "";
				
				$part = $this->getField('court');
				if ($part) {
					$strParts[] = $part;
				}
				
				$part = Zotero_Date::multipartToSQL($this->getField('date', true, true));
				if ($part) {
					$strParts[] = $part;
				}
				
				$creators = $this->getCreators();
				if ($creators && $creators[0]['creatorTypeID'] === $creatorTypeAuthor) {
					$strParts[] = $creators[0]['ref']->lastName;
				}
				
				$title = '[' . implode(', ', $strParts) . ']';
			}
		}
		
		return $title;
	}
	
	
	/**
	 * Returns all fields used in item
	 *
	 * @param	bool		$asNames		Return as field names
	 * @return	array				Array of field ids or names
	 */
	public function getUsedFields($asNames=false) {
		if (!$this->id) {
			return array();
		}
		
		$sql = "SELECT fieldID FROM itemData WHERE itemID=?";
		$stmt = Zotero_DB::getStatement($sql, true, Zotero_Shards::getByLibraryID($this->libraryID));
		$fields = Zotero_DB::columnQueryFromStatement($stmt, $this->id);
		if (!$fields) {
			$fields = array();
		}
		
		if ($asNames) {
			$fieldNames = array();
			foreach ($fields as $field) {
				$fieldNames[] = Zotero_ItemFields::getName($field);
			}
			$fields = $fieldNames;
		}
		
		return $fields;
	}
	
	
	/**
	 * Check if item exists in the database
	 *
	 * @return	bool			TRUE if the item exists, FALSE if not
	 */
	public function exists() {
		if (!$this->id) {
			throw new Exception('$this->id not set');
		}
		
		$sql = "SELECT COUNT(*) FROM items WHERE itemID=?";
		return !!Zotero_DB::valueQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
	}
	
	
	private function load($allowFail=false) {
		$this->loadPrimaryData(false, !$allowFail);
		$this->loadItemData();
		$this->loadCreators();
	}
	
	
	public function loadFromRow($row, $reload=false) {
		// If necessary or reloading, set the type and reinitialize $this->itemData
		if ($reload || (!$this->_itemTypeID && !empty($row['itemTypeID']))) {
			$this->setType($row['itemTypeID'], true);
		}
		
		foreach ($row as $field => $val) {
			if (!Zotero_Items::isPrimaryField($field)) {
				Z_Core::debug("'$field' is not a valid primary field", 1);
			}
			
			//Z_Core::debug("Setting field '$field' to '$val' for item " . $this->id);
			switch ($field) {
				case 'itemTypeID':
					$this->setType($val, true);
					break;
				
				default:
					$this->{"_$field"} = $val;
			}
		}
		
		$this->loaded['primaryData'] = true;
		$this->clearChanged('primaryData');
		$this->identified = true;
		if ($reload) {
			$this->clearPreloadedData();
		}
	}
	
	
	private function clearPreloadedData() {
		$this->dbRows = [];
		$this->bestAttachment = null;
		$this->storageFile = null;
		$this->tagIDs = null;
	}
	
	
	public static function getDBRowColumns($table) {
		return self::$dbRowColumns[$table];
	}
	
	
	/**
	 * Get this item's row from a table with one row per item
	 *
	 * The row is kept until the item is saved or reloaded.
	 *
	 * @return array|false - Row, or false if there's no row for the item
	 */
	private function getDBRow($table) {
		if (!isset($this->dbRows[$table])) {
			$sql = "SELECT " . self::$dbRowColumns[$table] . " FROM $table WHERE itemID=?";
			$stmt = Zotero_DB::getStatement($sql, true, Zotero_Shards::getByLibraryID($this->libraryID));
			$row = Zotero_DB::rowQueryFromStatement($stmt, $this->id);
			if (!$row) {
				return false;
			}
			$this->dbRows[$table] = $row;
		}
		return $this->dbRows[$table];
	}
	
	
	/**
	 * @param {Integer} $itemTypeID  itemTypeID to change to
	 * @param {Boolean} [$loadIn=false]  Internal call, so don't flag field as changed
	 */
	private function setType($itemTypeID, $loadIn=false) {
		if ($itemTypeID == $this->_itemTypeID) {
			return true;
		}
		
		// TODO: block switching to/from note or attachment
		
		if (!Zotero_ItemTypes::getID($itemTypeID)) {
			throw new Exception("Invalid itemTypeID", Z_ERROR_INVALID_INPUT);
		}
		
		$copiedFields = array();
		
		$oldItemTypeID = $this->_itemTypeID;
		
		if ($oldItemTypeID) {
			if ($loadIn) {
				throw new Exception('Cannot change type in loadIn mode');
			}
			if (!$this->loaded['itemData'] && $this->id) {
				$this->loadItemData();
			}
			
			$obsoleteFields = $this->getFieldsNotInType($itemTypeID);
			if ($obsoleteFields) {
				foreach($obsoleteFields as $oldFieldID) {
					// Try to get a base type for this field
					$baseFieldID =
						Zotero_ItemFields::getBaseIDFromTypeAndField($this->_itemTypeID, $oldFieldID);
					
					if ($baseFieldID) {
						$newFieldID =
							Zotero_ItemFields::getFieldIDFromTypeAndBase($itemTypeID, $baseFieldID);
						
						// If so, save value to copy to new field
						if ($newFieldID) {
							$copiedFields[] = array($newFieldID, $this->getField($oldFieldID));
						}
					}
					
					// Clear old field
					$this->setField($oldFieldID, false);
				}
			}
			
			foreach ($this->itemData as $fieldID => $value) {
				if (!is_null($this->itemData[$fieldID]) &&
						(!$obsoleteFields || !in_array($fieldID, $obsoleteFields))) {
					$copiedFields[] = array($fieldID, $this->getField($fieldID));
				}
			}
		}
		
		$this->_itemTypeID = $itemTypeID;
		
		if ($oldItemTypeID) {
			// Reset custom creator types to the default
			$creators = $this->getCreators();
			if ($creators) {
				foreach ($creators as $orderIndex=>$creator) {
					if (Zotero_CreatorTypes::isCustomType($creator['creatorTypeID'])) {
						continue;
					}
					if (!Zotero_CreatorTypes::isValidForItemType($creator['creatorTypeID'], $itemTypeID)) {
						// TODO: port
						
						// Reset to contributor (creatorTypeID 2), which exists in all
						$this->setCreator($orderIndex, $creator['ref'], 2);
					}
				}
			}
			
		}
		
		// If not custom item type, initialize $this->itemData with type-specific fields
		$this->itemData = array();
		if (!Zotero_ItemTypes::isCustomType($itemTypeID)) {
			$fields = Zotero_ItemFields::getItemTypeFields($itemTypeID);
			foreach($fields as $fieldID) {
				$this->itemData[$fieldID] = null;
			}
		}
		
		if ($copiedFields) {
			foreach($copiedFields as $copiedField) {
				$this->setField($copiedField[0], $copiedField[1]);
			}
		}
		
		if ($loadIn) {
			$this->loaded['itemData'] = false;
		}
		else {
			$this->changed['primaryData']['itemTypeID'] = true;
		}
		
		return true;
	}
	
	
	/*
	 * Find existing fields from current type that aren't in another
	 *
	 * If _allowBaseConversion_, don't return fields that can be converted
	 * via base fields (e.g. label => publisher => studio)
	 */
	private function getFieldsNotInType($itemTypeID, $allowBaseConversion=false) {
		$fieldIDs = array();
		
		foreach ($this->itemData as $fieldID => $val) {
			if (!is_null($val)) {
				if (Zotero_ItemFields::isValidForType($fieldID, $itemTypeID)) {
					continue;
				}
				
				if ($allowBaseConversion) {
					$baseID = Zotero_ItemFields::getBaseIDFromTypeAndField($this->itemTypeID, $fieldID);
					if ($baseID) {
						$newFieldID = Zotero_ItemFields::getFieldIDFromTypeAndBase($itemTypeID, $baseID);
						if ($newFieldID) {
							continue;
						}
					}
				}
				$fieldIDs[] = $fieldID;
			}
		}
		
		if (!$fieldIDs) {
			return false;
		}
		
		return $fieldIDs;
	}
	
	
	
	/**
	 * @param 	string|int	$field				Field name or ID
	 * @param	mixed		$value				Field value
	 * @param	bool		$loadIn				Populate the data fields without marking as changed
	 */
	public function setField($field, $value, $loadIn=false) {
		if (is_string($value)) {
			$value = trim($value);
		}
		
		if (empty($field)) {
			throw new Exception("Field not specified");
		}
		
		if ($field == 'id' || $field == 'libraryID' || $field == 'key') {
			return $this->setIdentifier($field, $value);
		}
		
		if (($this->_id || $this->_key) && !$this->loaded['primaryData']) {
			$this->loadPrimaryData();
		}
		
		// Primary field
		if (Zotero_Items::isPrimaryField($field)) {
			if ($loadIn) {
				throw new Exception("Cannot set primary field $field in loadIn mode");
			}
			
			switch ($field) {
			case 'itemTypeID':
				break;
				
			case 'dateAdded':
			case 'dateModified':
				if (Zotero_Date::isISO8601($value)) {
					$value = Zotero_Date::iso8601ToSQL($value);
				}
				break;
			
			case 'version':
				$value = (int) $value;
				break;
			
			case 'synced':
				$value = !!$value;
			
			default:
				throw new Exception("Primary field $field cannot be changed");
			}
			
			if ($this->{"_$field"} === $value) {
				Z_Core::debug("Field '$field' has not changed", 4);
				return false;
			}
			
			Z_Core::debug("Field $field has changed from " . $this->{"_$field"} . " to $value", 4);
			
			if ($field == 'itemTypeID') {
				$this->setType($value, $loadIn);
			}
			else {
				$this->{"_$field"} = $value;
				$this->changed['primaryData'][$field] = true;
			}
			return true;
		}
		
		//
		// itemData field
		//
		if ($field == 'accessDate' && Zotero_Date::isISO8601($value)) {
			$value = Zotero_Date::iso8601ToSQL($value);
		}
		
		if (!$this->_itemTypeID) {
			trigger_error('Item type must be set before setting field data', E_USER_ERROR);
		}
		
		// If existing item, load field data first unless we're already in
		// the middle of a load
		if ($this->_id) {
			if (!$loadIn && !$this->loaded['itemData']) {
				$this->loadItemData();
			}
		}
		else {
			$this->loaded['itemData'] = true;
		}
		
		$fieldID = Zotero_ItemFields::getID($field);
		
		if (!$fieldID) {
			throw new Exception("'$field' is not a valid itemData field", Z_ERROR_INVALID_INPUT);
		}
		
		if ($value === "" || $value === null) {
			$value = false;
		}
		
		if ($value !== false && !Zotero_ItemFields::isValidForType($fieldID, $this->_itemTypeID)) {
			$fieldName = Zotero_ItemFields::getName($fieldID);
			throw new Exception("'$fieldName' is not a valid field for type '"
				. Zotero_ItemTypes::getName($this->_itemTypeID) . "'", Z_ERROR_INVALID_INPUT);
		}
		
		if (!$loadIn) {
			// Save date field as multipart date
			if (Zotero_ItemFields::isDate($fieldID) && !Zotero_Date::isMultipart($value)) {
				$value = Zotero_Date::strToMultipart($value);
				if ($value === "") {
					$value = false;
				}
			}
			// Validate access date
			else if ($fieldID == Zotero_ItemFields::getID('accessDate')) {
				if ($value && (!Zotero_Date::isSQLDate($value) &&
						!Zotero_Date::isSQLDateTime($value) &&
						$value != 'CURRENT_TIMESTAMP')) {
					Z_Core::debug("Discarding invalid accessDate '" . $value . "'");
					return false;
				}
			}
			
			// If existing value, make sure it's actually changing
			if ((!isset($this->itemData[$fieldID]) && $value === false) ||
					(isset($this->itemData[$fieldID]) && $this->itemData[$fieldID] === $value)) {
				return false;
			}
			
			//Z_Core::debug("Field $field has changed from {$this->itemData[$fieldID]} to $value", 4);
			
			// TODO: Save a copy of the object before modifying?
		}
		
		$this->itemData[$fieldID] = $value;
		
		if (!$loadIn) {
			if (!isset($changed['itemData'])) {
				$changed['itemData'] = [];
			}
			$this->changed['itemData'][$fieldID] = true;
		}
		return true;
	}
	
	
	public function isNote() {
		return Zotero_ItemTypes::getName($this->getField('itemTypeID')) == 'note';
	}
	
	
	public function isAttachment() {
		return Zotero_ItemTypes::getName($this->getField('itemTypeID')) == 'attachment';
	}
	
	
	public function isFileAttachment() {
		if (!$this->isAttachment()) return false;
		$name = $this->attachmentLinkMode;
		return $name != "linked_url";
	}
	
	
	public function isImportedAttachment() {
		if (!$this->isAttachment()) return false;
		$name = $this->attachmentLinkMode;
		return $name == "imported_file" || $name == "imported_url";
	}
	
	
	public function isStoredFileAttachment() {
		if (!$this->isAttachment()) return false;
		$name = $this->attachmentLinkMode;
		return $name == "imported_file" || $name == "imported_url" || $name == "embedded_image";
	}
	
	
	public function isPDFAttachment() {
		if (!$this->isFileAttachment()) return false;
		return $this->attachmentContentType == 'application/pdf';
	}
	
	
	public function isEPUBAttachment() {
		if (!$this->isFileAttachment()) return false;
		return $this->attachmentContentType == 'application/epub+zip';
	}
	
	
	public function isHTMLAttachment() {
		if (!$this->isFileAttachment()) return false;
		return $this->attachmentContentType == 'text/html';
	}
	
	
	public function isEmbeddedImageAttachment() {
		if (!$this->isAttachment()) return false;
		$name = $this->attachmentLinkMode;
		return $name == "embedded_image";
	}
	
	
	public function isAnnotation() {
		return Zotero_ItemTypes::getName($this->getField('itemTypeID')) == 'annotation';
	}


	/**
	 * Check if this annotation needs an invalidProp warning for unsupported clients
	 */
	private function needsInvalidProp($schemaVersion) {
		if (!$this->isAnnotation() || !$schemaVersion || $schemaVersion >= 29) {
			return false;
		}
		// New annotation types
		if (in_array($this->annotationType, ['underline', 'text'])) {
			return true;
		}
		$parent = $this->getSource();
		$parentItem = Zotero_Items::get($this->_libraryID, $parent);
		if (!$parentItem) {
			throw new Exception("Parent item $this->_libraryID/$parent not found");
		}
		// Annotations on EPUBs or snapshots
		return in_array(
			$parentItem->attachmentContentType,
			['application/epub+zip', 'text/html']
		);
	}


	/**
	 * Whether the requesting client should receive the attachment lastRead property
	 *
	 * lastRead is stored in the cached response JSON client-neutrally (see toJSON()),
	 * so this gate is applied at serve time in toResponseJSON() instead of via the
	 * cache key, which uses effectiveSchemaVersion rather than the raw client value.
	 */
	private function lastReadVisibleToClient($schemaVersion) {
		// lastRead was added at schema version 42; clients that explicitly request an
		// older version don't expect it. (Clients that send no version are treated as
		// current.) Gate on the raw schemaVersion, since effectiveSchemaVersion can
		// snap a sub-42 value up past the boundary.
		if ($schemaVersion && $schemaVersion < 42) {
			return false;
		}
		// Android didn't handle lastRead until schema version 44, so omit it for older
		// Android clients (including version-less ones) regardless of the 42 gate above.
		if (str_contains($_SERVER['HTTP_USER_AGENT'] ?? '', 'Android') && $schemaVersion < 44) {
			return false;
		}
		// If a user upgrades to Zotero 9 and then downgrades, the DB schema version --
		// which determines what gets sent to the API -- will be >=42, but Zotero 7 and 8
		// don't support lastRead and would fail on an unknown property, so also check the
		// app version in the UA ("...  Gecko/20100101 Zotero/7.0.15"). Require the adjacent
		// Gecko token to restrict to the desktop app, so mobile clients stay unaffected
		// even when their version numbers reach this range.
		if (preg_match('#Gecko/\d+ Zotero/[78]\.#', $_SERVER['HTTP_USER_AGENT'] ?? '')) {
			return false;
		}
		return true;
	}


	private function getCreatorSummary() {
		if ($this->creatorSummary !== null) {
			return $this->creatorSummary;
		}
		
		$itemTypeID = $this->getField('itemTypeID');
		$creators = $this->getCreators();
		
		$creatorTypeIDsToTry = array(
			// First try for primary creator types
			Zotero_CreatorTypes::getPrimaryIDForType($itemTypeID),
			// Then try editors
			Zotero_CreatorTypes::getID('editor'),
			// Then try contributors
			Zotero_CreatorTypes::getID('contributor')
		);
		
		$localizedAnd = " and ";
		$etAl = " et al.";
		
		$creatorSummary = '';
		foreach ($creatorTypeIDsToTry as $creatorTypeID) {
			$loc = array();
			foreach ($creators as $orderIndex=>$creator) {
				if ($creator['creatorTypeID'] == $creatorTypeID) {
					$loc[] = $orderIndex;
					
					if (sizeOf($loc) == 3) {
						break;
					}
				}
			}
			
			switch (sizeOf($loc)) {
				case 0:
					continue 2;
				
				case 1:
					$creatorSummary = $creators[$loc[0]]['ref']->lastName;
					break;
				
				case 2:
					$creatorSummary = $creators[$loc[0]]['ref']->lastName
							. $localizedAnd
							. $creators[$loc[1]]['ref']->lastName;
					break;
				
				case 3:
					$creatorSummary = $creators[$loc[0]]['ref']->lastName . $etAl;
					break;
			}
			
			break;
		}
		
		$this->creatorSummary = $creatorSummary;
		return $creatorSummary;
	}
	
	
	private function getPublications() {
		if ($this->inPublications !== null) {
			return $this->inPublications;
		}
		
		if (!$this->__get('id')) {
			return false;
		}
		
		if (!is_numeric($this->id)) {
			throw new Exception("Invalid itemID");
		}
		
		// Only user items can be in My Publications
		$libraryType = Zotero_Libraries::getType($this->libraryID);
		if ($libraryType != 'user') {
			$inPublications = false;
		}
		else {
			$sql = "SELECT COUNT(*) FROM publicationsItems WHERE itemID=?";
			$stmt = Zotero_DB::getStatement($sql, true, Zotero_Shards::getByLibraryID($this->libraryID));
			$inPublications = !!Zotero_DB::valueQueryFromStatement($stmt, $this->id);
		}
		
		return $this->inPublications = $inPublications;
	}
	
	
	private function setPublications($val) {
		$inPublications = !!$val;
		
		if ($this->getPublications() == $inPublications) {
			Z_Core::debug("Publications state ($inPublications) hasn't changed for item $this->id");
			return;
		}
		
		if (empty($this->changed['inPublications'])) {
			$this->changed['inPublications'] = true;
		}
		$this->inPublications = $inPublications;
	}
	
	
	private function getCreatedByUserID() {
		$row = $this->getDBRow('groupItems');
		return $row ? $row['createdByUserID'] : false;
	}
	
	
	private function getLastModifiedByUserID() {
		$row = $this->getDBRow('groupItems');
		return $row ? $row['lastModifiedByUserID'] : false;
	}
	
	
	public function save($userID=false, $options=[]) {
		if (!$this->_libraryID) {
			trigger_error("Library ID must be set before saving", E_USER_ERROR);
		}
		
		Zotero_Items::editCheck($this, $userID);
		
		if (!$this->hasChanged()) {
			Z_Core::debug("Item $this->id has not changed");
			return false;
		}
		
		// Make sure there are no gaps in the creator indexes
		$creators = $this->getCreators();
		$lastPos = -1;
		foreach ($creators as $pos=>$creator) {
			if ($pos != $lastPos + 1) {
				trigger_error("Creator index $pos out of sequence for item $this->id", E_USER_ERROR);
			}
			$lastPos++;
		}
		
		// Disabled (see function comment)
		//$this->checkTopLevelAttachment();
		
		$shardID = Zotero_Shards::getByLibraryID($this->_libraryID);
		$isGroupLibrary = Zotero_Libraries::getType($this->_libraryID) == 'group';
		
		$env = [];
		
		Zotero_DB::beginTransaction();
		
		try {
			//
			// New item, insert and return id
			//
			if (!$this->id || (empty($this->changed['version']) && !$this->exists())) {
				Z_Core::debug('Saving data for new item to database');
				
				$isNew = $env['isNew'] = true;
				$sqlColumns = array();
				$sqlValues = array();
				
				// Fail fast on missing parents, so we don't burn ids or do unnecessary work
				if ($this->isAttachment() || $this->isNote() || $this->isAnnotation()) {
					$this->getSource();
				}
				
				//
				// Primary fields
				//
				$itemID = $this->_id = $this->_id ? $this->_id : Zotero_ID::get('items');
				$key = $this->_key = $this->_key ? $this->_key : Zotero_ID::getKey();
				
				$sqlColumns = array(
					'itemID',
					'itemTypeID',
					'libraryID',
					'key',
					'dateAdded',
					'dateModified',
					'serverDateModified',
					'version'
				);
				$timestamp = Zotero_DB::getTransactionTimestamp();
				$dateAdded = $this->_dateAdded ? $this->_dateAdded : $timestamp;
				$dateModified = $this->_dateModified ? $this->_dateModified : $timestamp;
				$version = Zotero_Libraries::getUpdatedVersion($this->_libraryID);
				$sqlValues = array(
					$itemID,
					$this->_itemTypeID,
					$this->_libraryID,
					$key,
					$dateAdded,
					$dateModified,
					$timestamp,
					$version
				);
				
				$sql = 'INSERT INTO items (`' . implode('`, `', $sqlColumns) . '`) VALUES (';
				// Insert placeholders for bind parameters
				for ($i=0; $i<sizeOf($sqlValues); $i++) {
					$sql .= '?, ';
				}
				$sql = substr($sql, 0, -2) . ')';
				
				// Save basic data to items table
				try {
					$insertID = Zotero_DB::query($sql, $sqlValues, $shardID);
				}
				catch (Exception $e) {
					if (strpos($e->getMessage(), "Incorrect datetime value") !== false) {
						preg_match("/Incorrect datetime value: '([^']+)'/", $e->getMessage(), $matches);
						throw new Exception("=Invalid date value '{$matches[1]}' for item $key", Z_ERROR_INVALID_INPUT);
					}
					throw $e;
				}
				if (!$this->_id) {
					if (!$insertID) {
						throw new Exception("Item id not available after INSERT");
					}
					$itemID = $insertID;
					$this->_serverDateModified = $timestamp;
				}
				
				$createdByUserID = $userID;
				
				// Remove from delete log if present, and if group item restore the previous
				// createdByUserID (e.g., in case another user is doing a Replace Online Library
				// or choosing the local version for conflict resolution)
				$deleteFromLog = true;
				if ($isGroupLibrary) {
					$sql = "SELECT version, data FROM syncDeleteLogKeys "
						. "WHERE libraryID=? AND objectType='item' AND `key`=?";
					$row = Zotero_DB::rowQuery($sql, [$this->_libraryID, $key], $shardID);
					if ($row) {
						$data = json_decode($row['data']);
						if (!empty($data->createdByUserID)) {
							$createdByUserID = $data->createdByUserID;
						}
					}
					else {
						$deleteFromLog = false;
					}
				}
				if ($deleteFromLog) {
					$sql = "DELETE FROM syncDeleteLogKeys "
						. "WHERE libraryID=? AND objectType='item' AND `key`=?";
					Zotero_DB::query($sql, [$this->_libraryID, $key], $shardID);
				}
				
				// Group item data
				if ($isGroupLibrary && $createdByUserID) {
					$sql = "INSERT INTO groupItems VALUES (?, ?, ?)";
					Zotero_DB::query($sql, [$itemID, $createdByUserID, $userID], $shardID);
				}
				
				//
				// ItemData
				//
				if (!empty($this->changed['itemData'])) {
					// Use manual bound parameters to speed things up
					$origInsertSQL = "INSERT INTO itemData (itemID, fieldID, value) VALUES ";
					$insertSQL = $origInsertSQL;
					$insertParams = array();
					$insertCounter = 0;
					$maxInsertGroups = 40;
					
					$max = Zotero_Items::$maxDataValueLength;
					
					$fieldIDs = array_keys($this->changed['itemData']);
					
					foreach ($fieldIDs as $fieldID) {
						$value = $this->getField($fieldID, true, false, true);
						
						if ($value == 'CURRENT_TIMESTAMP'
								&& Zotero_ItemFields::getID('accessDate') == $fieldID) {
							$value = Zotero_DB::getTransactionTimestamp();
						}
						
						// Check length
						if (strlen($value) > $max) {
							$fieldName = Zotero_ItemFields::getLocalizedString($fieldID);
							$msg = "=$fieldName field value " .
								 "'" . mb_substr($value, 0, 50) . "…' too long";
							if ($this->_key) {
								$msg .= " for item '" . $this->_libraryID . "/" . $key . "'";
							}
							throw new Exception($msg, Z_ERROR_FIELD_TOO_LONG);
						}
						
						if ($insertCounter < $maxInsertGroups) {
							$insertSQL .= "(?,?,?),";
							$insertParams = array_merge(
								$insertParams,
								array($itemID, $fieldID, $value)
							);
						}
						
						if ($insertCounter == $maxInsertGroups - 1) {
							$insertSQL = substr($insertSQL, 0, -1);
							$stmt = Zotero_DB::getStatement($insertSQL, true, $shardID);
							Zotero_DB::queryFromStatement($stmt, $insertParams);
							$insertSQL = $origInsertSQL;
							$insertParams = array();
							$insertCounter = -1;
						}
						
						$insertCounter++;
					}
					
					if ($insertCounter > 0 && $insertCounter < $maxInsertGroups) {
						$insertSQL = substr($insertSQL, 0, -1);
						$stmt = Zotero_DB::getStatement($insertSQL, true, $shardID);
						Zotero_DB::queryFromStatement($stmt, $insertParams);
					}
				}
				
				//
				// Creators
				//
				if (!empty($this->changed['creators'])) {
					$indexes = array_keys($this->changed['creators']);
					
					// TODO: group queries
					
					$sql = "INSERT INTO itemCreators
								(itemID, creatorID, creatorTypeID, orderIndex) VALUES ";
					$placeholders = array();
					$sqlValues = array();
					
					$cacheRows = array();
					
					foreach ($indexes as $orderIndex) {
						Z_Core::debug('Adding creator in position ' . $orderIndex, 4);
						$creator = $this->getCreator($orderIndex);
						
						if (!$creator) {
							continue;
						}
						
						if ($creator['ref']->hasChanged()) {
							Z_Core::debug("Auto-saving changed creator {$creator['ref']->id}");
							try {
								$creator['ref']->save();
							}
							catch (Exception $e) {
								// TODO: Provide the item in question
								/*if (strpos($e->getCode() == Z_ERROR_CREATOR_TOO_LONG)) {
									$msg = $e->getMessage();
									$msg = str_replace(
										"with this name and shorten it.",
										"with this name, or paste '$key' into the quick search bar "
										. "in the Zotero toolbar, and shorten the name."
									);
									throw new Exception($msg, Z_ERROR_CREATOR_TOO_LONG);
								}*/
								throw $e;
							}
						}
						
						$placeholders[] = "(?, ?, ?, ?)";
						array_push(
							$sqlValues,
							$itemID,
							$creator['ref']->id,
							$creator['creatorTypeID'],
							$orderIndex
						);
						
						$cacheRows[] = array(
							'creatorID' => $creator['ref']->id,
							'creatorTypeID' => $creator['creatorTypeID'],
							'orderIndex' => $orderIndex
						);
					}
					
					if ($sqlValues) {
						$sql = $sql . implode(',', $placeholders);
						Zotero_DB::query($sql, $sqlValues, $shardID);
					}
				}
				
				
				// Deleted item
				if (!empty($this->changed['deleted'])) {
					if ($this->_deleted) {
						$sql = "REPLACE INTO deletedItems (itemID) VALUES (?)";
					}
					else {
						$sql = "DELETE FROM deletedItems WHERE itemID=?";
					}
					Zotero_DB::query($sql, $itemID, $shardID);
				}
				
				
				// My Publications item
				if (!empty($this->changed['inPublications'])) {
					if ($this->getPublications()) {
						$sql = "INSERT IGNORE INTO publicationsItems (itemID) VALUES (?)";
					}
					else {
						$sql = "DELETE FROM publicationsItems WHERE itemID=?";
					}
					Zotero_DB::query($sql, $itemID, $shardID);
					Zotero_Notifier::trigger('modify', 'publications', $this->libraryID);
				}
				
				
				// Note
				if ($this->isNote() || !empty($this->changed['note'])) {
					if (!$this->isNote() && !$this->isAttachment()) {
						throw new Exception("Only notes and attachments can have notes");
					}
					if ($this->isEmbeddedImageAttachment()) {
						throw new Exception("Embedded image attachments cannot have notes");
					}
					
					if (!is_string($this->noteText)) {
						$this->noteText = '';
					}
					// If we don't have a sanitized note, generate one
					if (is_null($this->noteTextSanitized)) {
						$noteTextSanitized = Zotero_Notes::sanitize($this->noteText);
						
						// But if note is sanitized already, store empty string
						if ($this->noteText === $noteTextSanitized) {
							$this->noteTextSanitized = '';
						}
						else {
							$this->noteTextSanitized = $noteTextSanitized;
						}
					}
					
					$this->noteTitle = Zotero_Notes::noteToTitle(
						$this->noteTextSanitized === '' ? $this->noteText : $this->noteTextSanitized
					);
					
					$sql = "INSERT INTO itemNotes
							(itemID, sourceItemID, note, noteSanitized, title, hash)
							VALUES (?,?,?,?,?,?)";
					$parent = $this->isNote() ? $this->getSource() : null;
					if ($parent) {
						$parentItem = Zotero_Items::get($this->_libraryID, $parent);
						if (!$parentItem) {
							throw new Exception("Parent item $parent not found");
						}
						if (!$parentItem->isRegularItem()) {
							throw new Exception(
								// Keep in sync with Errors.inc.php
								"Parent item $this->_libraryID/$parentItem->key cannot be a note or attachment",
								Z_ERROR_INVALID_ITEM_PARENT
							);
						}
					}
					
					$hash = $this->noteText ? md5($this->noteText) : '';
					$bindParams = array(
						$itemID,
						$parent ? $parent : null,
						$this->noteText !== null ? $this->noteText : '',
						$this->noteTextSanitized,
						$this->noteTitle,
						$hash
					);
					
					try {
						Zotero_DB::query($sql, $bindParams, $shardID);
					}
					catch (Exception $e) {
						if (strpos($e->getMessage(), "Incorrect string value") !== false) {
							throw new Exception("=Invalid character in note '" . Zotero_Utilities::ellipsize($this->noteTitle, 70) . "'", Z_ERROR_INVALID_INPUT);
						}
						throw ($e);
					}
					Zotero_Notes::updateNoteCache($this->_libraryID, $itemID, $this->noteText);
					Zotero_Notes::updateHash($this->_libraryID, $itemID, $hash);
				}
				
				
				// Attachment
				if ($this->isAttachment()) {
					$sql = "INSERT INTO itemAttachments "
						. "(itemID, sourceItemID, linkMode, mimeType, charsetID, path, storageModTime, storageHash, lastRead) "
						. "VALUES (?,?,?,?,?,?,?,?,?)";
					$isEmbeddedImage = $this->attachmentLinkMode == 'embedded_image';
					
					$parent = $this->getSource();
					if ($parent) {
						$parentItem = Zotero_Items::get($this->_libraryID, $parent);
						if (!$parentItem) {
							throw new Exception("Parent item $parent not found");
						}
						$parentKey = $parentItem->key;
						// Don't allow item to be set as its own parent
						if ($parentKey == $this->_key) {
							// Keep in sync with Zotero_Errors::parseException
							throw new Exception(
								"Item $this->_libraryID/$this->key cannot be a child of itself",
								Z_ERROR_ITEM_PARENT_SET_TO_SELF
							);
						}
						if ($parentItem->getSource()) {
							// Only embedded-image attachments can have child items as parents
							if (!$isEmbeddedImage) {
								throw new Exception("=Parent item $parentKey cannot be a child item", Z_ERROR_INVALID_INPUT);
							}
						}
						// Parent item must be a regular item, or, if this is an embedded image, a
						// note
						if (!($parentItem->isRegularItem()
								|| ($isEmbeddedImage && $parentItem->isNote()))) {
							throw new Exception(
								// Keep in sync with Errors.inc.php
								"Parent item $this->_libraryID/$parentItem->key cannot be a note or attachment",
								Z_ERROR_INVALID_ITEM_PARENT
							);
						}
					}
					else if ($isEmbeddedImage) {
						throw new Exception("Embedded-image attachment must have a parent item", Z_ERROR_INVALID_INPUT);
					}
					
					$contentType = $this->attachmentContentType;
					if ($isEmbeddedImage && strpos($contentType, 'image/') !== 0) {
						throw new Exception("Embedded-image attachment must have an image content type", Z_ERROR_INVALID_INPUT);
					}
					
					$linkMode = Zotero_Attachments::linkModeNameToNumber($this->attachmentLinkMode);
					$charsetID = Zotero_CharacterSets::getID($this->attachmentCharset);
					$path = $this->attachmentPath;
					$storageModTime = $this->attachmentStorageModTime;
					$storageHash = $this->attachmentStorageHash;
					$lastRead = $this->attachmentLastRead;

					$bindParams = array(
						$itemID,
						$parent ? $parent : null,
						$linkMode + 1,
						$this->attachmentMIMEType,
						$charsetID ? $charsetID : null,
						$path ? $path : '',
						$storageModTime ? $storageModTime : null,
						$storageHash ? $storageHash : null,
						$lastRead ? $lastRead : null
					);
					Zotero_DB::query($sql, $bindParams, $shardID);
				}
				
				// Annotation
				if ($this->isAnnotation()) {
					$parent = $this->getSource();
					if (!$parent) {
						throw new Exception("Annotation item must have a parent item", Z_ERROR_INVALID_INPUT);
					}
					$parentItem = Zotero_Items::get($this->_libraryID, $parent);
					if (!$parentItem) {
						throw new Exception("Parent item $this->_libraryID/$parent not found");
					}
					if (!$parentItem->isFileAttachment()) {
						throw new Exception(
							"Parent item $parentItem->libraryKey of annotation must be a file attachment",
							Z_ERROR_INVALID_INPUT
						);
					}
					// Note, highlight, and underline supported for PDFs, EPUBs, and snapshots
					if (in_array($this->annotationType, ["note", "highlight", "underline"])) {
						if (!in_array($parentItem->attachmentContentType, ['application/pdf', 'application/epub+zip', 'text/html'])) {
							throw new Exception(
								// TEMP
								//"Parent item $parentItem->libraryKey of $this->annotationType annotation must be a PDF, EPUB, or HTML attachment",
								"Parent item $parentItem->libraryKey of $this->annotationType annotation must be a PDF attachment",
								Z_ERROR_INVALID_INPUT
							);
						}
					}
					// For other annotation types, only PDFs
					else if ($parentItem->attachmentContentType != 'application/pdf') {
						throw new Exception(
							"Parent attachment $parentItem->libraryKey of $this->annotationType annotation must be a PDF",
							Z_ERROR_INVALID_INPUT
						);
					}
					if (!empty($this->annotationText) && !in_array($this->annotationType, ['highlight', 'underline'])) {
						throw new Exception(
							"'annotationText' can only be set for highlight and underline annotations",
							Z_ERROR_INVALID_INPUT
						);
					}
					
					// Default color to yellow if not specified
					if (!$this->annotationColor) {
						$this->annotationColor = Zotero_Items::$defaultAnnotationColor;
					}
					
					$color = $this->annotationColor;
					if ($color) {
						// Strip '#' from hex color
						if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
							trigger_error("Invalid annotationColor", E_USER_ERROR);
						}
						$color = substr($color, 1);
					}
					
					$sql = "INSERT INTO itemAnnotations "
						. "(itemID, parentItemID, `type`, authorName, text, comment, color, pageLabel, sortIndex, position) "
						. "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
					$params = [
						$itemID,
						$parent,
						$this->annotationType,
						$this->annotationAuthorName,
						$this->annotationText,
						$this->annotationComment,
						$color,
						$this->annotationPageLabel,
						$this->annotationSortIndex,
						$this->annotationPosition,
					];
					Zotero_DB::query($sql, $params, $shardID);
				}
				
				// Sort fields
				$sortTitle = Zotero_Items::getSortTitle($this->getDisplayTitle(true));
				$title = $this->getField('title', false, true);
				if (mb_substr($sortTitle ?? '', 0, 5) == mb_substr($title ?? '', 0, 5)) {
					$sortTitle = null;
				}
				$creatorSummary = $this->isRegularItem()
					? mb_strcut($this->getCreatorSummary(true), 0, Zotero_Creators::$creatorSummarySortLength)
					: '';
				$sql = "INSERT INTO itemSortFields (itemID, sortTitle, creatorSummary) VALUES (?, ?, ?)";
				Zotero_DB::query($sql, array($itemID, $sortTitle, $creatorSummary), $shardID);
				
				//
				// Source item id
				//
				if ($sourceItemID = $this->getSource()) {
					$newSourceItem = Zotero_Items::get($this->_libraryID, $sourceItemID);
					if (!$newSourceItem) {
						throw new Exception("Cannot set source to invalid item");
					}
					
					switch (Zotero_ItemTypes::getName($this->_itemTypeID)) {
						case 'note':
							$newSourceItem->incrementNoteCount();
							break;
						case 'attachment':
							$newSourceItem->incrementAttachmentCount();
							break;
						case 'annotation':
							$newSourceItem->incrementAnnotationCount();
							break;
					}
					
					// Set the top-level item id, which is used in searches
					$topLevelItemID = $sourceItemID;
					$topLevelItem = $newSourceItem;
					while ($nextID = $topLevelItem->getSource()) {
						$topLevelItemID = $nextID;
						$topLevelItem = Zotero_Items::get($this->_libraryID, $topLevelItemID);
					}
					Zotero_Items::setTopLevelItem([$itemID], $topLevelItemID, $shardID);
				}
				
				// Collections
				if (!empty($this->changed['collections'])) {
					if ($this->isEmbeddedImageAttachment()) {
						throw new Exception("Embedded image attachments cannot be assigned to collections");
					}
					
					foreach ($this->collections as $collectionKey) {
						$collection = Zotero_Collections::getByLibraryAndKey($this->_libraryID, $collectionKey);
						if (!$collection) {
							throw new Exception(
								"Collection $this->_libraryID/$collectionKey doesn't exist",
								Z_ERROR_COLLECTION_NOT_FOUND
							);
						}
						$collection->addItem($itemID);
					}
				}
				
				// Tags
				if (!empty($this->changed['tags'])) {
					if ($this->isEmbeddedImageAttachment()) {
						throw new Exception("Embedded image attachments cannot have tags");
					}
					
					foreach ($this->tags as $tag) {
						$tagID = Zotero_Tags::getID($this->libraryID, $tag->name, $tag->type);
						if ($tagID) {
							$tagObj = Zotero_Tags::get($this->_libraryID, $tagID);
						}
						else {
							$tagObj = new Zotero_Tag;
							$tagObj->libraryID = $this->_libraryID;
							$tagObj->name = $tag->name;
							$tagObj->type = (int) ($tag->type ? $tag->type : 0);
						}
						$tagObj->addItem($this->_key);
						$tagObj->save();
					}
				}
 				
				// Related items
				if (!empty($this->changed['relations'])) {
					if ($this->isEmbeddedImageAttachment()) {
						throw new Exception("Embedded image attachments cannot have relations");
					}
					
					$uri = Zotero_URI::getItemURI($this);
					
					$sql = "INSERT IGNORE INTO relations "
						 . "(relationID, libraryID, `key`, subject, predicate, object) "
						 . "VALUES (?, ?, ?, ?, ?, ?)";
					$insertStatement = Zotero_DB::getStatement($sql, false, $shardID);
					foreach ($this->relations as $rel) {
						$insertStatement->execute(
							array(
								Zotero_ID::get('relations'),
								$this->_libraryID,
								Zotero_Relations::makeKey($uri, $rel[0], $rel[1]),
								$uri,
								$rel[0],
								$rel[1]
							)
						);
					}
				}
			}
			
			//
			// Existing item, update
			//
			else {
				Z_Core::debug('Updating database with new item data for item '
					. $this->_libraryID . '/' . $this->_key, 4);
				
				$isNew = $env['isNew'] = false;
				
				//
				// Primary fields
				//
				$sql = "UPDATE items SET ";
				$sqlValues = array();
				
				$timestamp = Zotero_DB::getTransactionTimestamp();
				$version = Zotero_Libraries::getUpdatedVersion($this->_libraryID);
				
				$updateFields = array(
					'itemTypeID',
					'libraryID',
					'key',
					'dateAdded',
					'dateModified'
				);
				
				if (!empty($this->changed['primaryData'])) {
					foreach ($updateFields as $updateField) {
						if (in_array($updateField, $this->changed['primaryData'])) {
							$sql .= "`$updateField`=?, ";
							$sqlValues[] = $this->{"_$updateField"};
						}
					}
				}
				
				$sql .= "serverDateModified=?, version=? WHERE itemID=?";
				array_push(
					$sqlValues,
					$timestamp,
					$version,
					$this->_id
				);
				
				Zotero_DB::query($sql, $sqlValues, $shardID);
				
				$this->_serverDateModified = $timestamp;
				
				// Group item data -- skip lastModifiedByUserID update for changes that
				// don't count as modifying the item (e.g., collection membership, relations)
				if ($isGroupLibrary && $userID
						&& empty($options['skipLastModifiedByUserIDUpdate'])) {
					$sql = "INSERT INTO groupItems VALUES (?, ?, ?)
								ON DUPLICATE KEY UPDATE lastModifiedByUserID=?";
					Zotero_DB::query($sql, array($this->_id, null, $userID, $userID), $shardID);
				}
				
				
				//
				// ItemData
				//
				if (!empty($this->changed['itemData'])) {
					$del = array();
					
					$origReplaceSQL = "REPLACE INTO itemData (itemID, fieldID, value) VALUES ";
					$replaceSQL = $origReplaceSQL;
					$replaceParams = array();
					$replaceCounter = 0;
					$maxReplaceGroups = 40;
					
					$max = Zotero_Items::$maxDataValueLength;
					
					$fieldIDs = array_keys($this->changed['itemData']);
					
					foreach ($fieldIDs as $fieldID) {
						$value = $this->getField($fieldID, true, false, true);
						
						// If field changed and is empty, mark row for deletion
						if ($value === "") {
							$del[] = $fieldID;
							continue;
						}
						
						if ($value == 'CURRENT_TIMESTAMP'
								&& Zotero_ItemFields::getID('accessDate') == $fieldID) {
							$value = Zotero_DB::getTransactionTimestamp();
						}
						
						// Check length
						if (strlen($value) > $max) {
							$fieldName = Zotero_ItemFields::getLocalizedString($fieldID);
							$msg = "=$fieldName field value " .
								 "'" . mb_substr($value, 0, 50) . "...' too long";
							if ($this->_key) {
								$msg .= " for item '" . $this->_libraryID
									. "/" . $this->_key . "'";
							}
							throw new Exception($msg, Z_ERROR_FIELD_TOO_LONG);
						}
						
						if ($replaceCounter < $maxReplaceGroups) {
							$replaceSQL .= "(?,?,?),";
							$replaceParams = array_merge($replaceParams,
								array($this->_id, $fieldID, $value)
							);
						}
						
						if ($replaceCounter == $maxReplaceGroups - 1) {
							$replaceSQL = substr($replaceSQL, 0, -1);
							$stmt = Zotero_DB::getStatement($replaceSQL, true, $shardID);
							Zotero_DB::queryFromStatement($stmt, $replaceParams);
							$replaceSQL = $origReplaceSQL;
							$replaceParams = array();
							$replaceCounter = -1;
						}
						$replaceCounter++;
					}
					
					if ($replaceCounter > 0 && $replaceCounter < $maxReplaceGroups) {
						$replaceSQL = substr($replaceSQL, 0, -1);
						$stmt = Zotero_DB::getStatement($replaceSQL, true, $shardID);
						Zotero_DB::queryFromStatement($stmt, $replaceParams);
					}
					
					// Update memcached with used fields
					$fids = array();
					foreach ($this->itemData as $fieldID=>$value) {
						if ($value !== false && $value !== null) {
							$fids[] = $fieldID;
						}
					}
					
					// Delete blank fields
					if ($del) {
						$sql = 'DELETE from itemData WHERE itemID=? AND fieldID IN (';
						$sqlParams = array($this->_id);
						foreach ($del as $d) {
							$sql .= '?, ';
							$sqlParams[] = $d;
						}
						$sql = substr($sql, 0, -2) . ')';
						
						Zotero_DB::query($sql, $sqlParams, $shardID);
					}
				}
				
				//
				// Creators
				//
				if (!empty($this->changed['creators'])) {
					$indexes = array_keys($this->changed['creators']);
					
					$sql = "INSERT INTO itemCreators
								(itemID, creatorID, creatorTypeID, orderIndex) VALUES ";
					$placeholders = array();
					$sqlValues = array();
					
					$cacheRows = array();
					
					foreach ($indexes as $orderIndex) {
						Z_Core::debug('Creator in position ' . $orderIndex . ' has changed', 4);
						$creator = $this->getCreator($orderIndex);
						
						$sql2 = 'DELETE FROM itemCreators WHERE itemID=? AND orderIndex=?';
						Zotero_DB::query($sql2, array($this->_id, $orderIndex), $shardID);
						
						if (!$creator) {
							continue;
						}
						
						if ($creator['ref']->hasChanged()) {
							Z_Core::debug("Auto-saving changed creator {$creator['ref']->id}");
							$creator['ref']->save();
						}
						
						
						$placeholders[] = "(?, ?, ?, ?)";
						array_push(
							$sqlValues,
							$this->_id,
							$creator['ref']->id,
							$creator['creatorTypeID'],
							$orderIndex
						);
					}
					
					if ($sqlValues) {
						$sql = $sql . implode(',', $placeholders);
						Zotero_DB::query($sql, $sqlValues, $shardID);
					}
				}
				
				// Deleted item
				if (!empty($this->changed['deleted'])) {
					$deleted = $this->getDeleted();
					if ($deleted) {
						$sql = "REPLACE INTO deletedItems (itemID) VALUES (?)";
					}
					else {
						$sql = "DELETE FROM deletedItems WHERE itemID=?";
					}
					Zotero_DB::query($sql, $this->_id, $shardID);
				}
				
				// My Publications item
				if (!empty($this->changed['inPublications'])) {
					if ($this->getPublications()) {
						$sql = "INSERT IGNORE INTO publicationsItems (itemID) VALUES (?)";
					}
					else {
						$sql = "DELETE FROM publicationsItems WHERE itemID=?";
					}
					Zotero_DB::query($sql, $this->_id, $shardID);
					Zotero_Notifier::trigger('modify', 'publications', $this->libraryID);
				}
				
				
				// Changing parent
				if (!empty($this->changed['source'])) {
					$parent = $this->getSource();
					
					// In case this was previously a standalone item, delete from any collections
					// it may have been in
					$sql = "DELETE FROM collectionItems WHERE itemID=?";
					Zotero_DB::query($sql, $this->_id, $shardID);
					
					// Verify annotation parent change
					if ($this->isAnnotation()) {
						if (!$parent) {
							throw new Exception(
								"Annotation must have a parent item",
								Z_ERROR_INVALID_INPUT
							);
						}
						$parentItem = Zotero_Items::get($this->_libraryID, $parent);
						if (!$parentItem) {
							throw new Exception(
								"Parent item $parent not found",
								Z_ERROR_ITEM_NOT_FOUND
							);
						}
						if (in_array($this->annotationType, ["note", "highlight", "underline"])) {
							if (!$parentItem->isPDFAttachment() && !$parentItem->isEPUBAttachment() && !$parentItem->isHTMLAttachment()) {
								throw new Exception(
									// TEMP
									//"Parent item of $this->annotationType annotation must be a PDF, EPUB, or HTML attachment",
									"Parent item of $this->annotationType annotation must be a PDF attachment",
									Z_ERROR_INVALID_INPUT
								);
							}
						}
						else {
							if (!$parentItem->isPDFAttachment()) {
								throw new Exception(
									"Parent item of $this->annotationType annotation must be a PDF attachment",
									Z_ERROR_INVALID_INPUT
								);
							}
						}
	
					}
					
					// Don't allow parent change for embedded-image attachment
					if ($this->isEmbeddedImageAttachment()) {
						throw new Exception(
							"Cannot change parent item of embedded-image attachment",
							Z_ERROR_INVALID_INPUT
						);
					}
				}
				
				//
				// Note or attachment note
				//
				if (!empty($this->changed['note'])) {
					if (!$this->isNote() && !$this->isAttachment()) {
						throw new Exception("Only notes and attachments can have notes");
					}
					if ($this->isEmbeddedImageAttachment()) {
						throw new Exception("Embedded image attachments cannot have notes");
					}
					
					// If we don't have a sanitized note, generate one
					if (is_null($this->noteTextSanitized)) {
						$noteTextSanitized = Zotero_Notes::sanitize($this->noteText);
						// But if note is sanitized already, store empty string
						if ($this->noteText == $noteTextSanitized) {
							$this->noteTextSanitized = '';
						}
						else {
							$this->noteTextSanitized = $noteTextSanitized;
						}
					}
					
					$this->noteTitle = Zotero_Notes::noteToTitle(
						$this->noteTextSanitized === '' ? $this->noteText : $this->noteTextSanitized
					);
					
					// Only record sourceItemID in itemNotes for notes
					if ($this->isNote()) {
						$sourceItemID = $this->getSource();
					}
					$sourceItemID = !empty($sourceItemID) ? $sourceItemID : null;
					$hash = $this->noteText ? md5($this->noteText) : '';
					$sql = "INSERT INTO itemNotes "
						. "(itemID, sourceItemID, note, noteSanitized, title, hash) "
						. "VALUES (?,?,?,?,?,?) "
						. "ON DUPLICATE KEY UPDATE "
							. "sourceItemID=VALUES(sourceItemID), "
							. "note=VALUES(note), "
							. "noteSanitized=VALUES(noteSanitized), "
							. "title=VALUES(title), "
							. "hash=VALUES(hash)";
					$bindParams = array(
						$this->_id,
						$sourceItemID, $this->noteText, $this->noteTextSanitized, $this->noteTitle, $hash
					);
					Zotero_DB::query($sql, $bindParams, $shardID);
					Zotero_Notes::updateNoteCache($this->_libraryID, $this->_id, $this->noteText);
					Zotero_Notes::updateHash($this->_libraryID, $this->_id, $hash);
					
					// TODO: handle changed source?
				}
				
				// Attachment
				if (!empty($this->changed['attachmentData'])) {
					$isEmbeddedImage = $this->attachmentLinkMode == 'embedded_image';
					
					$sql = "INSERT INTO itemAttachments
						(
							itemID,
							sourceItemID,
							linkMode,
							mimeType,
							charsetID,
							path,
							storageModTime,
							storageHash,
							lastRead
						)
						VALUES (?,?,?,?,?,?,?,?,?)
						ON DUPLICATE KEY UPDATE
							sourceItemID=VALUES(sourceItemID),
							linkMode=VALUES(linkMode),
							mimeType=VALUES(mimeType),
							charsetID=VALUES(charsetID),
							path=VALUES(path),
							storageModTime=VALUES(storageModTime),
							storageHash=VALUES(storageHash),
							lastRead=VALUES(lastRead)";
					$parent = $this->getSource();
					if ($parent) {
						$parentItem = Zotero_Items::get($this->_libraryID, $parent);
						if (!$parentItem) {
							throw new Exception("Parent item $parent not found");
						}
						if ($parentItem->getSource()) {
							// Only embedded-image attachments can have child items as parents
							if (!$isEmbeddedImage) {
								$parentKey = $parentItem->key;
								throw new Exception("=Parent item $parentKey cannot be a child attachment", Z_ERROR_INVALID_INPUT);
							}
						}
						// Parent item must be a regular item, or, if this is an embedded image, a
						// note
						if (!($parentItem->isRegularItem()
								|| ($isEmbeddedImage && $parentItem->isNote()))) {
							throw new Exception(
								// Keep in sync with Errors.inc.php
								"Parent item $this->_libraryID/$parentItem->key cannot be a note or attachment",
								Z_ERROR_INVALID_ITEM_PARENT
							);
						}
					}
					
					$linkMode = Zotero_Attachments::linkModeNameToNumber($this->attachmentLinkMode);
					$charsetID = Zotero_CharacterSets::getID($this->attachmentCharset);
					$path = $this->attachmentPath;
					$storageModTime = $this->attachmentStorageModTime;
					$storageHash = $this->attachmentStorageHash;
					$lastRead = $this->attachmentLastRead;

					$bindParams = array(
						$this->_id,
						$parent ? $parent : null,
						$linkMode + 1,
						$this->attachmentMIMEType,
						$charsetID ? $charsetID : null,
						$path ? $path : '',
						$storageModTime ? $storageModTime : null,
						$storageHash ? $storageHash : null,
						$lastRead ? $lastRead : null
					);
					Zotero_DB::query($sql, $bindParams, $shardID);
					
					// If the storage hash changed, clear the file association. We can't just
					// associate with an existing file if one exists because the file might be
					// stored in WebDAV, and we don't want to affect the user's quota.
					if (!empty($this->changed['attachmentData']['storageHash'])) {
						Zotero_Storage::deleteFileItemInfo($this);
					}
				}
				
				// Annotation
				if (!empty($this->changed['annotationData'])) {
					if (!empty($this->annotationText) && !in_array($this->annotationType, ['highlight', 'underline'])) {
						throw new Exception(
							"'annotationText' can only be set for highlight and underline annotations",
							Z_ERROR_INVALID_INPUT
						);
					}
					
					$color = $this->annotationColor;
					if ($color) {
						// Strip '#' from hex color
						if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
							throw new Exception("Invalid annotationColor");
						}
						$color = substr($color, 1);
					}
					
					$sql = "INSERT INTO itemAnnotations "
						. "(itemID, parentItemID, `type`, authorName, text, comment, color, pageLabel, sortIndex, position) "
						. "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) "
						. "ON DUPLICATE KEY UPDATE "
						. "parentItemID=VALUES(parentItemID), "
						. "`type`=VALUES(`type`), "
						. "authorName=VALUES(authorName), "
						. "text=VALUES(text), "
						. "comment=VALUES(comment), "
						. "color=VALUES(color), "
						. "pageLabel=VALUES(pageLabel), "
						. "sortIndex=VALUES(sortIndex), "
						. "position=VALUES(position)";
					$params = [
						$this->_id,
						$this->getSource(),
						$this->annotationType,
						$this->annotationAuthorName,
						$this->annotationText,
						$this->annotationComment,
						$color,
						$this->annotationPageLabel,
						$this->annotationSortIndex,
						$this->annotationPosition,
					];
					Zotero_DB::query($sql, $params, $shardID);
				}
				
				// Sort fields
				if (!empty($this->changed['primaryData']['itemTypeID'])
						|| !empty($this->changed['itemData'])
						|| !empty($this->changed['creators'])) {
					$sql = "UPDATE itemSortFields SET sortTitle=?";
					$params = array();
					
					$sortTitle = Zotero_Items::getSortTitle($this->getDisplayTitle(true));
					$title = $this->getField('title', false, true);
					if (mb_substr($sortTitle ?? '', 0, 5) == mb_substr($title ?? '', 0, 5)) {
						$sortTitle = null;
					}
					$params[] = $sortTitle;
					
					if (!empty($this->changed['creators'])) {
						$creatorSummary = mb_strcut($this->getCreatorSummary(true), 0, Zotero_Creators::$creatorSummarySortLength);
						$sql .= ", creatorSummary=?";
						$params[] = $creatorSummary;
					}
					
					$sql .= " WHERE itemID=?";
					$params[] = $this->_id;
					
					Zotero_DB::query($sql, $params, $shardID);
				}
				
				//
				// Source item id
				//
				if (!empty($this->changed['source'])) {
					$type = Zotero_ItemTypes::getName($this->_itemTypeID);
					$Type = ucwords($type);
					
					$parent = $this->getSource();
					
					// Update DB, if not a note, attachment, or annotation we already changed above
					if ((empty($this->changed['note']) || !$this->isNote())
							&& empty($this->changed['attachmentData'])
							&& empty($this->changed['annotationData'])) {
						$column = $this->isAnnotation() ? "parentItemID" : "sourceItemID";
						$sql = "UPDATE item" . $Type . "s SET $column=? WHERE itemID=?";
						$bindParams = array(
							$parent ? $parent : null,
							$this->_id
						);
						Zotero_DB::query($sql, $bindParams, $shardID);
					}
					
					$descendantItemIDs = $this->getDescendants();
					// If there's a parent item, find the top-level item and set it for this and any
					// descendant items
					if ($parent) {
						$descendantItemIDs[] = $this->_id;
						$topLevelItemID = $parent;
						$topLevelItem = Zotero_Items::get($this->_libraryID, $topLevelItemID);
						while ($nextID = $topLevelItem->getSource()) {
							$topLevelItemID = $nextID;
							$topLevelItem = Zotero_Items::get($this->_libraryID, $topLevelItemID);
						}
						
						Zotero_Items::setTopLevelItem($descendantItemIDs, $topLevelItemID, $shardID);
					}
					// If no parent, clear this item's top-level item and set this item as the
					// top-level item for any descendant items
					else {
						Zotero_Items::clearTopLevelItem($this->_id, $shardID);
						Zotero_Items::setTopLevelItem($descendantItemIDs, $this->_id, $shardID);
					}
				}
				
				
				if (false && !empty($this->changed['source'])) {
					trigger_error("Unimplemented", E_USER_ERROR);
					
					$newItem = Zotero_Items::get($this->_libraryID, $sourceItemID);
					// FK check
					if ($newItem) {
						if ($sourceItemID) {
						}
						else {
							trigger_error("Cannot set $type source to invalid item $sourceItemID", E_USER_ERROR);
						}
					}
					
					$oldSourceItemID = $this->getSource();
					
					if ($oldSourceItemID == $sourceItemID) {
						Z_Core::debug("$Type source hasn't changed", 4);
					}
					else {
						$oldItem = Zotero_Items::get($this->_libraryID, $oldSourceItemID);
						if ($oldSourceItemID && $oldItem) {
						}
						else {
							//$oldItemNotifierData = null;
							Z_Core::debug("Old source item $oldSourceItemID didn't exist in setSource()", 2);
						}
						
						// If this was an independent item, remove from any collections where it
						// existed previously and add source instead if there is one
						if (!$oldSourceItemID) {
							$sql = "SELECT collectionID FROM collectionItems WHERE itemID=?";
							$changedCollections = Zotero_DB::query($sql, $itemID, $shardID);
							if ($changedCollections) {
								trigger_error("Unimplemented", E_USER_ERROR);
								if ($sourceItemID) {
									$sql = "UPDATE OR REPLACE collectionItems "
										. "SET itemID=? WHERE itemID=?";
									Zotero_DB::query($sql, array($sourceItemID, $this->_id), $shardID);
								}
								else {
									$sql = "DELETE FROM collectionItems WHERE itemID=?";
									Zotero_DB::query($sql, $this->_id, $shardID);
								}
							}
						}
						
						$sql = "UPDATE item{$Type}s SET sourceItemID=?
								WHERE itemID=?";
						$bindParams = array(
							$sourceItemID ? $sourceItemID : null,
							$itemID
						);
						Zotero_DB::query($sql, $bindParams, $shardID);
						
						//Zotero.Notifier.trigger('modify', 'item', $this->_id, notifierData);
						
						// Update the counts of the previous and new sources
						if ($oldItem) {
							/*
							switch ($type) {
								case 'note':
									$oldItem->decrementNoteCount();
									break;
								case 'attachment':
									$oldItem->decrementAttachmentCount();
									break;
							}
							*/
							//Zotero.Notifier.trigger('modify', 'item', oldSourceItemID, oldItemNotifierData);
						}
						
						if ($newItem) {
							/*
							switch ($type) {
								case 'note':
									$newItem->incrementNoteCount();
									break;
								case 'attachment':
									$newItem->incrementAttachmentCount();
									break;
							}
							*/
							//Zotero.Notifier.trigger('modify', 'item', sourceItemID, newItemNotifierData);
						}
					}
				}
				
				// Collections
				if (!empty($this->changed['collections'])) {
					$oldCollections = $this->previousData['collections'];
					$newCollections = $this->collections;
					
					$toAdd = array_diff($newCollections, $oldCollections);
					$toRemove = array_diff($oldCollections, $newCollections);
					
					foreach ($toAdd as $collectionKey) {
						$collection = Zotero_Collections::getByLibraryAndKey($this->_libraryID, $collectionKey);
						if (!$collection) {
							throw new Exception(
								"Collection $this->_libraryID/$collectionKey doesn't exist",
								Z_ERROR_COLLECTION_NOT_FOUND
							);
						}
						$collection->addItem($this->_id);
					}
					
					foreach ($toRemove as $collectionKey) {
						$collection = Zotero_Collections::getByLibraryAndKey($this->_libraryID, $collectionKey);
						$collection->removeItem($this->_id);
					}
				}
				
				if (!empty($this->changed['tags'])) {
					$oldTags = $this->previousData['tags'];
					$newTags = $this->tags;
					
					$cmp = function ($a, $b) {
						return strcmp($a->name . $a->type, $b->name . $b->type);
					};
					$toAdd = array_udiff($newTags, $oldTags, $cmp);
					$toRemove = array_udiff($oldTags, $newTags, $cmp);
					
					foreach ($toAdd as $tag) {
						$name = $tag->name;
						$type = $tag->type;
						
						$tagID = Zotero_Tags::getID($this->_libraryID, $name, $type);
						if (!$tagID) {
							$tag = new Zotero_Tag;
							$tag->libraryID = $this->_libraryID;
							$tag->name = $name;
							$tag->type = $type;
							$tagID = $tag->save();
						}
						
						$tag = Zotero_Tags::get($this->_libraryID, $tagID);
						$tag->addItem($this->_key);
						$tag->save();
					}
					
					foreach ($toRemove as $tag) {
						$tag->removeItem($this->_key);
						$tag->save();
					}
				}
				
				// Related items
				if (!empty($this->changed['relations'])) {
					$removed = [];
					$new = [];
					$current = $this->relations;
					
					// TEMP
					// Convert old-style related items into relations
					$sql = "SELECT `key` FROM itemRelated IR "
						 . "JOIN items I ON (IR.linkedItemID=I.itemID) "
						 . "WHERE IR.itemID=?";
					$toMigrate = Zotero_DB::columnQuery($sql, $this->_id, $shardID);
					if ($toMigrate) {
						$prefix = Zotero_URI::getLibraryURI($this->_libraryID) . "/items/";
						$new = array_map(function ($key) use ($prefix) {
							return [
								Zotero_Relations::$relatedItemPredicate,
								$prefix . $key
							];
						}, $toMigrate);
						$sql = "DELETE FROM itemRelated WHERE itemID=?";
						Zotero_DB::query($sql, $this->_id, $shardID);
					}
					
					foreach ($this->previousData['relations'] as $rel) {
						if (array_search($rel, $current) === false) {
							$removed[] = $rel;
						}
					}
					
					foreach ($current as $rel) {
						if (array_search($rel, $this->previousData['relations']) !== false) {
							continue;
						}
						$new[] = $rel;
					}
					
					$uri = Zotero_URI::getItemURI($this);
					
					if ($removed) {
						$sql = "DELETE FROM relations WHERE libraryID=? AND `key`=?";
						$deleteStatement = Zotero_DB::getStatement($sql, false, $shardID);
						
						foreach ($removed as $rel) {
							$params = [
								$this->_libraryID,
								Zotero_Relations::makeKey($uri, $rel[0], $rel[1])
							];
							$deleteStatement->execute($params);
							
							// TEMP
							// For owl:sameAs, delete reverse as well, since the client
							// can save that way
							if ($rel[0] == Zotero_Relations::$linkedObjectPredicate) {
								$params = [
									$this->_libraryID,
									Zotero_Relations::makeKey($rel[1], $rel[0], $uri)
								];
								$deleteStatement->execute($params);
							}
						}
					}
					
					if ($new) {
						$sql = "INSERT IGNORE INTO relations "
						     . "(relationID, libraryID, `key`, subject, predicate, object) "
						     . "VALUES (?, ?, ?, ?, ?, ?)";
						$insertStatement = Zotero_DB::getStatement($sql, false, $shardID);
						
						foreach ($new as $rel) {
							$insertStatement->execute(
								array(
									Zotero_ID::get('relations'),
									$this->_libraryID,
									Zotero_Relations::makeKey($uri, $rel[0], $rel[1]),
									$uri,
									$rel[0],
									$rel[1]
								)
							);
							
							// If adding a related item, the version on that item has to be
							// updated as well (if it exists). Otherwise, requests for that
							// item will return cached data without the new relation.
							if ($rel[0] == Zotero_Relations::$relatedItemPredicate) {
								$relatedItem = Zotero_URI::getURIItem($rel[1]);
								if (!$relatedItem) {
									Z_Core::debug("Related item " . $rel[1] . " does not exist "
										. "for item " . $this->libraryKey);
									continue;
								}
								// If item has already changed, assume something else is taking
								// care of saving it and don't do so now, to avoid endless loops
								// with circular relations
								if ($relatedItem->hasChanged()) {
									continue;
								}
								$relatedItem->updateVersion($userID);
								Zotero_API::addSideEffectKey($relatedItem->key);
							}
						}
					}
				}
			}
			
			Zotero_DB::commit();
		}
		
		catch (Exception $e) {
			Zotero_DB::rollback();
			throw ($e);
		}
		
		$this->finalizeSave($env);
		$this->clearPreloadedData();
		
		if ($isNew) {
			Zotero_Notifier::trigger('add', 'item', $this->_libraryID . "/" . $this->_key);
			return $this->_id;
		}
		
		Zotero_Notifier::trigger('modify', 'item', $this->_libraryID . "/" . $this->_key);
		return true;
	}
	
	
	/**
	 * Update the item's version without changing any data
	 */
	public function updateVersion($userID) {
		$this->changed['version'] = true;
		$this->save($userID, [
			'skipDateModifiedUpdate' => true,
			'skipLastModifiedByUserIDUpdate' => true
		]);
	}
	
	
	/*
	 * Returns the number of creators for this item
	 */
	public function numCreators() {
		if ($this->id && !$this->loaded['creators']) {
			$this->loadCreators();
		}
		return sizeOf($this->creators);
	}
	
	
	/**
	 * @param	int
	 * @return	Zotero_Creator
	 */
	public function getCreator($orderIndex) {
		if ($this->id && !$this->loaded['creators']) {
			$this->loadCreators();
		}
		
		return isset($this->creators[$orderIndex])
			? $this->creators[$orderIndex] : false;
	}
	
	
	/**
	 * Gets the creators in this object
	 *
	 * @return	array				Array of Zotero_Creator objects
	 */
	public function getCreators() {
		if ($this->id && !$this->loaded['creators']) {
			$this->loadCreators();
		}
		return $this->creators;
	}
	
	
	public function setCreator($orderIndex, Zotero_Creator $creator, $creatorTypeID) {
		if ($this->id && !$this->loaded['creators']) {
			$this->loadCreators();
		}
		else {
			$this->loaded['creators'] = true;
		}
		
		if (!is_integer($orderIndex)) {
			throw new Exception("orderIndex must be an integer");
		}
		if (!($creator instanceof Zotero_Creator)) {
			throw new Exception("creator must be a Zotero_Creator object");
		}
		if (!is_integer($creatorTypeID)) {
			throw new Exception("creatorTypeID must be an integer");
		}
		if (!Zotero_CreatorTypes::getID($creatorTypeID)) {
			throw new Exception("Invalid creatorTypeID '$creatorTypeID'");
		}
		if ($this->libraryID != $creator->libraryID) {
			throw new Exception("Creator library IDs don't match");
		}
		
		// If creatorTypeID isn't valid for this type, use the primary type
		if (!Zotero_CreatorTypes::isValidForItemType($creatorTypeID, $this->itemTypeID)) {
			$msg = "Invalid creator type $creatorTypeID for item type " . $this->itemTypeID
					. " -- changing to primary creator";
			Z_Core::debug($msg);
			$creatorTypeID = Zotero_CreatorTypes::getPrimaryIDForType($this->itemTypeID);
		}
		
		// If creator already exists at this position, cancel
		if (isset($this->creators[$orderIndex])
				&& $this->creators[$orderIndex]['ref']->id == $creator->id
				&& $this->creators[$orderIndex]['creatorTypeID'] == $creatorTypeID
				&& !$creator->hasChanged()) {
			Z_Core::debug("Creator in position $orderIndex hasn't changed", 4);
			return false;
		}
		
		$this->creators[$orderIndex]['ref'] = $creator;
		$this->creators[$orderIndex]['creatorTypeID'] = $creatorTypeID;
		$this->changed['creators'][$orderIndex] = true;
		return true;
	}
	
	
	/*
	* Remove a creator and shift others down
	*/
	public function removeCreator($orderIndex) {
		if ($this->id && !$this->loaded['creators']) {
			$this->loadCreators();
		}
		
		if (!isset($this->creators[$orderIndex])) {
			trigger_error("No creator exists at position $orderIndex", E_USER_ERROR);
		}
		
		$this->creators[$orderIndex] = false;
		array_splice($this->creators, $orderIndex, 1);
		for ($i=$orderIndex, $max=sizeOf($this->creators)+1; $i<$max; $i++) {
			$this->changed['creators'][$i] = true;
		}
		return true;
	}
	
	
	public function isRegularItem() {
		return !($this->isNote() || $this->isAttachment() || $this->isAnnotation());
	}
	
	
	public function isTopLevelItem() {
		return $this->isRegularItem() || !$this->getSourceKey();
	}
	
	
	public function numChildren($includeTrashed=false) {
		if ($this->isRegularItem()) {
			return $this->numNotes($includeTrashed) + $this->numAttachments($includeTrashed);
		}
		if ($this->isNote()) {
			return $this->numAttachments($includeTrashed);
		}
		if ($this->isPDFAttachment()) {
			return $this->numAnnotations($includeTrashed);
		}
		throw new Exception("Invalid item type");
	}
	
	// TODO: Cache
	public function numPublicationsChildren() {
		if (!$this->isRegularItem()) {
			throw new Exception("numPublicationsNotes() cannot be called on note or attachment items");
		}
		
		if (!$this->id) {
			return 0;
		}
		
		$shardID = Zotero_Shards::getByLibraryID($this->libraryID);
		
		$sql = "SELECT COUNT(*) FROM itemNotes INo "
			. "JOIN publicationsItems PI USING (itemID) "
			. "LEFT JOIN deletedItems DI USING (itemID) "
			. "WHERE INo.sourceItemID=? AND DI.itemID IS NULL";
		$numNotes = Zotero_DB::valueQuery($sql, $this->id, $shardID);
		
		$sql = "SELECT COUNT(*) FROM itemAttachments IA "
			. "JOIN publicationsItems PI USING (itemID) "
			. "LEFT JOIN deletedItems DI USING (itemID) "
			. "WHERE IA.sourceItemID=? AND DI.itemID IS NULL";
		$numAttachments = Zotero_DB::valueQuery($sql, $this->id, $shardID);
		
		return $numNotes + $numAttachments;
	}
	
	
	//
	//
	// Child item methods
	//
	//
	public function getDescendants() {
		$isRegularItem = $this->isRegularItem();
		$isNote = $this->isNote();
		$isFileAttachment = $this->isFileAttachment() && !$this->isEmbeddedImageAttachment();
		
		if (!($isRegularItem || $isNote || $isFileAttachment)) {
			return [];
		}
		
		$id = $this->id;
		$shardID = Zotero_Shards::getByLibraryID($this->_libraryID);
		
		// Get child items
		$sqlParts = [];
		$sqlParams = [];
		if ($isRegularItem || $isNote) {
			$sqlParts[] = "SELECT itemID FROM itemAttachments WHERE sourceItemID=?";
			$sqlParams[] = $id;
		}
		if ($isRegularItem) {
			$sqlParts[] = "SELECT itemID FROM itemNotes WHERE sourceItemID=?";
			$sqlParams[] = $id;
		}
		if ($isFileAttachment) {
			$sqlParts[] = "SELECT itemID FROM itemAnnotations WHERE parentItemID=?";
			$sqlParams[] = $id;
		}
		$itemIDs = Zotero_DB::columnQuery(implode(" UNION ", $sqlParts), $sqlParams, $shardID);
		if (!$itemIDs) {
			return [];
		}
		
		// Get descendant items of child items, recursively
		foreach ($itemIDs as $itemID) {
			$item = Zotero_Items::get($this->_libraryID, $itemID);
			$descendentItemIDs = $item->getDescendants();
			// TODO: Remove conditional after upgrade to PHP 7.3 -- 7.2 logs warning on empty array
			if ($descendentItemIDs) {
				array_push($itemIDs, ...$descendentItemIDs);
			}
		}
		
		return $itemIDs;
	}
	
	
	/**
	* Get the itemID of the source item for a note or file
	**/
	public function getSource() {
		if (isset($this->sourceItem)) {
			if (!$this->sourceItem) {
				return false;
			}
			if (is_int($this->sourceItem)) {
				return $this->sourceItem;
			}
			$sourceItem = Zotero_Items::getByLibraryAndKey($this->libraryID, $this->sourceItem);
			if (!$sourceItem) {
				// Keep in sync with Zotero_Errors::parseException
				throw new Exception("Parent item $this->libraryID/$this->sourceItem doesn't exist", Z_ERROR_ITEM_NOT_FOUND);
			}
			// Replace stored key with id
			$this->sourceItem = $sourceItem->id;
			return $sourceItem->id;
		}
		
		if (!$this->id) {
			return false;
		}
		
		if ($this->isNote()) {
			$Type = 'Note';
		}
		else if ($this->isAttachment()) {
			$Type = 'Attachment';
		}
		else if ($this->isAnnotation()) {
			$Type = 'Annotation';
		}
		else {
			return false;
		}
		
		if ($Type == 'Attachment') {
			$row = $this->getDBRow('itemAttachments');
			$sourceItemID = $row ? $row['sourceItemID'] : false;
		}
		else {
			$col = $Type == 'Annotation' ? 'parentItemID' : 'sourceItemID';
			$sql = "SELECT $col FROM item{$Type}s WHERE itemID=?";
			$stmt = Zotero_DB::getStatement($sql, true, Zotero_Shards::getByLibraryID($this->libraryID));
			$sourceItemID = Zotero_DB::valueQueryFromStatement($stmt, $this->id);
		}
		
		if (!$sourceItemID) {
			$sourceItemID = false;
		}
		$this->sourceItem = $sourceItemID;
		return $sourceItemID;
	}
	
	
	/**
	 * Get the key of the source item for a note or file
	 * @return	{String}
	 */
	public function getSourceKey() {
		if (isset($this->sourceItem)) {
			if (is_int($this->sourceItem)) {
				$sourceItem = Zotero_Items::get($this->libraryID, $this->sourceItem);
				return $sourceItem->key;
			}
			return $this->sourceItem;
		}
		
		if (!$this->id) {
			return false;
		}
		
		if ($this->isNote()) {
			$Type = 'Note';
		}
		else if ($this->isAttachment()) {
			$Type = 'Attachment';
		}
		else if ($this->isAnnotation()) {
			$Type = 'Annotation';
		}
		else {
			return false;
		}
		
		$col = $Type == 'Annotation' ? 'parentItemID' : 'sourceItemID';
		$sql = "SELECT `key` FROM item{$Type}s A JOIN items B ON (A.$col=B.itemID) WHERE A.itemID=?";
		$key = Zotero_DB::valueQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
		if (!$key) {
			$key = false;
		}
		$this->sourceItem = $key;
		return $key;
	}
	
	
	public function setSource($sourceItemID) {
		if ($this->isNote()) {
			$type = 'note';
			$Type = 'Note';
		}
		else if ($this->isAttachment()) {
			$type = 'attachment';
			$Type = 'Attachment';
		}
		else if ($this->isAnnotation()) {
			$type = 'annotation';
			$Type = 'Annotation';
		}
		else {
			throw new Exception("setSource() can be called only on notes, attachments, and annotations");
		}
		
		$this->sourceItem = $sourceItemID;
		$this->changed['source'] = true;
	}
	
	
	public function setSourceKey($sourceItemKey) {
		if ($this->isNote()) {
			$type = 'note';
			$Type = 'Note';
		}
		else if ($this->isAttachment()) {
			$type = 'attachment';
			$Type = 'Attachment';
		}
		else if ($this->isAnnotation()) {
			$type = 'annotation';
			$Type = 'Annotation';
		}
		else {
			throw new Exception("setSourceKey() can be called only on notes, attachments, and annotations");
		}
		
		$oldSourceItemID = $this->getSource();
		if ($oldSourceItemID) {
			$sourceItem = Zotero_Items::get($this->libraryID, $oldSourceItemID);
			$oldSourceItemKey = $sourceItem->key;
		}
		else {
			$oldSourceItemKey = null;
		}
		if ($oldSourceItemKey == $sourceItemKey) {
			Z_Core::debug("Source item has not changed in Zotero_Item->setSourceKey()");
			return false;
		}
		
		$this->sourceItem = $sourceItemKey ? $sourceItemKey : false;
		$this->changed['source'] = true;
		
		return true;
	}
	
	
	/**
	 * Returns number of child attachments of item
	 *
	 * @param	{Boolean}	includeTrashed		Include trashed child items in count
	 * @return	{Integer}
	 */
	public function numAttachments($includeTrashed=false) {
		if (!$this->isRegularItem() && !$this->isNote()) {
			throw new Exception("numAttachments() can only be called on regular items and notes");
		}
		
		if (!$this->id) {
			return 0;
		}
		
		if (!isset($this->numAttachments)) {
			$sql = "SELECT COUNT(*) FROM itemAttachments WHERE sourceItemID=?";
			$this->numAttachments = (int) Zotero_DB::valueQuery(
				$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
			);
		}
		
		$deleted = 0;
		if ($includeTrashed) {
			$sql = "SELECT COUNT(*) FROM itemAttachments JOIN deletedItems USING (itemID)
					WHERE sourceItemID=?";
			$deleted = (int) Zotero_DB::valueQuery(
				$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
			);
		}
		
		return $this->numAttachments + $deleted;
	}
	
	
	public function incrementAttachmentCount() {
		$this->numAttachments++;
	}
	
	
	public function decrementAttachmentCount() {
		$this->numAttachments--;
	}
	
	
	//
	//
	// Note methods
	//
	//
	/**
	 * Get the first line of the note for display in the items list
	 *
	 * Note: Note titles can also come from Zotero.Items.cacheFields()!
	 *
	 * @return	{String}
	 */
	public function getNoteTitle() {
		if (!$this->isNote() && !$this->isAttachment()) {
			throw ("getNoteTitle() can only be called on notes and attachments");
		}
		
		if ($this->noteTitle !== null) {
			return $this->noteTitle;
		}
		
		if (!$this->id) {
			return '';
		}
		
		$sql = "SELECT title FROM itemNotes WHERE itemID=?";
		$title = Zotero_DB::valueQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
		
		$this->noteTitle = $title ? $title : '';
		return $this->noteTitle;
	}

	
	
	/**
	* Get the text of an item note
	**/
	public function getNote($sanitized=false, $htmlspecialchars=false) {
		if (!$this->isNote() && !$this->isAttachment()) {
			throw new Exception("getNote() can only be called on notes and attachments");
		}
		
		if (!$this->id) {
			return '';
		}
		
		// Store access time for later garbage collection
		//$this->noteAccessTime = new Date();
		
		if ($sanitized) {
			if ($htmlspecialchars) {
				throw new Exception('$sanitized and $htmlspecialchars cannot currently be used together');
			}
			
			if (is_null($this->noteText)) {
				$sql = "SELECT note, noteSanitized, serverDateModified FROM itemNotes "
					. "JOIN items USING (itemID) WHERE itemID=?";
				$row = Zotero_DB::rowQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
				if (!$row) {
					$row = ['note' => '', 'noteSanitized' => '', 'serverDateModified' => null];
				}
				$this->noteText = $row['note'];
				if (!$row['serverDateModified'] || $row['serverDateModified'] >= '2017-04-01') {
					$this->noteTextSanitized = $row['noteSanitized'];
				}
				else {
					$this->noteTextSanitized = Zotero_Notes::sanitize($row['note']);
				}
			}
			// Empty string means the original note is sanitized
			return $this->noteTextSanitized === '' ? $this->noteText : $this->noteTextSanitized;
		}
		
		if (is_null($this->noteText)) {
			$note = Zotero_Notes::getCachedNote($this->libraryID, $this->id);
			if ($note === false) {
				$sql = "SELECT note FROM itemNotes WHERE itemID=?";
				$note = Zotero_DB::valueQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
			}
			$this->noteText = $note !== false ? $note : '';
		}
		
		if ($this->noteText !== '' && $htmlspecialchars) {
			$noteHash = $this->getNoteHash();
			if ($noteHash) {
				$cacheKey = "htmlspecialcharsNote_$noteHash";
				$note = Z_Core::$MC->get($cacheKey);
				if ($note === false) {
					$note = htmlspecialchars($this->noteText);
					Z_Core::$MC->set($cacheKey, $note);
				}
			}
			else {
				error_log("WARNING: Note hash is empty");
				$note = htmlspecialchars($this->noteText);
			}
			return $note;
		}
		
		return $this->noteText;
	}
	
	
	/**
	* Set an item note
	*
	* Note: This can only be called on notes and attachments
	**/
	public function setNote($text) {
		if (!is_string($text)) {
			$text = '';
		}
		
		if (mb_strlen($text) > Zotero_Notes::$MAX_NOTE_LENGTH) {
			// UTF-8 &nbsp; (0xC2 0xA0) isn't trimmed by default
			$whitespace = chr(0x20) . chr(0x09) . chr(0x0A) . chr(0x0D)
							. chr(0x00) . chr(0x0B) . chr(0xC2) . chr(0xA0);
			$excerpt = iconv(
				"UTF-8",
				"UTF-8//IGNORE",
				Zotero_Notes::noteToTitle(trim($text), true)
			);
			$excerpt = trim($excerpt, $whitespace);
			// If tag-stripped version is empty, just return raw HTML
			if ($excerpt == '') {
				$excerpt = iconv(
					"UTF-8",
					"UTF-8//IGNORE",
					preg_replace(
						'/\s+/',
						' ',
						mb_substr(trim($text), 0, Zotero_Notes::$MAX_TITLE_LENGTH)
					)
				);
				$excerpt = html_entity_decode($excerpt);
				$excerpt = trim($excerpt, $whitespace);
			}
			
			$msg = "=Note '" . $excerpt . "...' too long";
			if ($this->key) {
				$msg .= " for item '" . $this->libraryID . "/" . $this->key . "'";
			}
			throw new Exception($msg, Z_ERROR_NOTE_TOO_LONG);
		}
		
		$sanitizedText = Zotero_Notes::sanitize($text);
		
		if ($sanitizedText === $this->getNote(true)) {
			Z_Core::debug("Note text hasn't changed in setNote()");
			return;
		}
		
		$this->noteText = $text;
		// If sanitized version is the same as original, store empty string
		if ($text === $sanitizedText) {
			$this->noteTextSanitized = '';
		}
		else {
			$this->noteTextSanitized = $sanitizedText;
		}
		$this->changed['note'] = true;
	}
	
	
	/**
	 * Returns number of child notes of item
	 *
	 * @param	{Boolean}	includeTrashed		Include trashed child items in count
	 * @return	{Integer}
	 */
	public function numNotes($includeTrashed=false) {
		if (!$this->isRegularItem()) {
			throw new Exception("numNotes() cannot be called on note or attachment items");
		}
		
		if (!$this->id) {
			return 0;
		}
		
		if (!isset($this->numNotes)) {
			$sql = "SELECT COUNT(*) FROM itemNotes WHERE sourceItemID=?";
			$this->numNotes = (int) Zotero_DB::valueQuery(
				$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
			);
		}
		
		$deleted = 0;
		if ($includeTrashed) {
			$sql = "SELECT COUNT(*) FROM itemNotes WHERE sourceItemID=? AND
					itemID IN (SELECT itemID FROM deletedItems)";
			$deleted = (int) Zotero_DB::valueQuery(
				$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
			);
		}
		
		return $this->numNotes + $deleted;
	}
	
	
	public function incrementNoteCount() {
		$this->numNotes++;
	}
	
	
	public function decrementNoteCount() {
		$this->numNotes--;
	}
	
	
	//
	//
	// Methods dealing with item notes
	//
	//
	/**
	* Returns an array of note itemIDs for this item
	**/
	public function getNotes() {
		if ($this->isNote()) {
			throw new Exception("getNotes() cannot be called on items of type 'note'");
		}
		
		if (!$this->id) {
			return array();
		}
		
		$sql = "SELECT N.itemID FROM itemNotes N NATURAL JOIN items
				WHERE sourceItemID=? ORDER BY title";
		
		/*
		if (Zotero.Prefs.get('sortNotesChronologically')) {
			sql += " ORDER BY dateAdded";
			return Zotero.DB.columnQuery(sql, $this->id);
		}
		*/
		
		$itemIDs = Zotero_DB::columnQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
		if (!$itemIDs) {
			return array();
		}
		return $itemIDs;
	}
	
	
	//
	//
	// Attachment methods
	//
	//
	/**
	 * Get the link mode of an attachment
	 *
	 * @return {String} - Possible return values specified Zotero.Attachments (e.g. 'imported_url')
	 */
	private function getAttachmentLinkMode() {
		if (!$this->isAttachment()) {
			throw new Exception("attachmentLinkMode can only be retrieved for attachment items");
		}
		
		if ($this->attachmentData['linkMode'] !== null) {
			return $this->attachmentData['linkMode'];
		}
		
		if (!$this->id) {
			return null;
		}
		
		$row = $this->getDBRow('itemAttachments');
		$linkMode = (int) ($row ? $row['linkMode'] : false);
		return $this->attachmentData['linkMode'] = Zotero_Attachments::linkModeNumberToName($linkMode);
	}
	
	
	/**
	 * Get the MIME type of an attachment (e.g. 'text/plain')
	 */
	private function getAttachmentMIMEType() {
		if (!$this->isAttachment()) {
			trigger_error("attachmentMIMEType can only be retrieved for attachment items", E_USER_ERROR);
		}
		
		if ($this->attachmentData['mimeType'] !== null) {
			return $this->attachmentData['mimeType'];
		}
		
		if (!$this->id) {
			return '';
		}
		
		$row = $this->getDBRow('itemAttachments');
		$mimeType = $row ? $row['mimeType'] : false;
		if (!$mimeType) {
			$mimeType = '';
		}
		
		// TEMP: Strip some invalid characters
		$mimeType = iconv("UTF-8", "ASCII//IGNORE", $mimeType);
		$mimeType = preg_replace('/[^\x{0009}\x{000a}\x{000d}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}]+/u', '', $mimeType);
		
		$this->attachmentData['mimeType'] = $mimeType;
		return $mimeType;
	}
	
	
	/**
	 * Get the character set of an attachment
	 *
	 * @return	string					Character set name
	 */
	private function getAttachmentCharset() {
		if (!$this->isAttachment()) {
			trigger_error("attachmentCharset can only be retrieved for attachment items", E_USER_ERROR);
		}
		
		if ($this->attachmentData['charset'] !== null) {
			return $this->attachmentData['charset'];
		}
		
		if (!$this->id) {
			return '';
		}
		
		$row = $this->getDBRow('itemAttachments');
		$charset = $row ? $row['charsetID'] : false;
		if ($charset) {
			$charset = Zotero_CharacterSets::getName($charset);
		}
		else {
			$charset = '';
		}
		
		$this->attachmentData['charset'] = $charset;
		return $charset;
	}
	
	
	private function getAttachmentFilename() {
		if (!$this->isAttachment()) {
			throw new Exception("attachmentFilename can only be retrieved for attachment items");
		}
		
		if (!$this->isStoredFileAttachment()) {
			throw new Exception("attachmentFilename cannot be retrieved for linked attachments");
		}
		
		if ($this->attachmentData['filename'] !== null) {
			return $this->attachmentData['filename'];
		}
		
		if (!$this->id) {
			return '';
		}
		
		$path = $this->attachmentPath;
		if (!$path) {
			return '';
		}
		
		// Strip "storage:"
		$filename = substr($path, 8);
		// TODO: Remove after classic sync is remove and existing values are batch-converted
		$filename = Zotero_Attachments::decodeRelativeDescriptorString($filename);
		
		$this->attachmentData['filename'] = $filename;
		return $filename;
	}
	
	
	private function getAttachmentField($field) {
		$fullField = "attachment" . ucfirst($field);
		if (!$this->isAttachment()) {
			throw new Exception("$fullField can only be retrieved for attachment items");
		}
		
		switch ($field) {
			case 'path':
				$defaultType = 'string';
				break;
			
			case 'storageModTime':
			case 'storageHash':
			case 'lastRead':
				$defaultType = 'null';
				break;
			
			default:
				throw new Exception("Invalid field '$field'");
		}
		
		// If the value was explicitly set to null (e.g., clearing lastRead), the changed
		// flag distinguishes that from the initial null (meaning "not yet loaded from DB")
		if ($this->attachmentData[$field] !== null
				|| !empty($this->changed['attachmentData'][$field])) {
			return $this->attachmentData[$field];
		}
		
		if (!$this->id) {
			return $defaultType == 'string' ? '' : null;
		}
		
		$row = $this->getDBRow('itemAttachments');
		$val = $row ? $row[$field] : false;
		
		if ($defaultType == 'string') {
			if (!$val) {
				$val = '';
			}
		}
		else if ($defaultType == 'null') {
			if ($val === false) {
				$val = null;
			}
		}
		
		$this->attachmentData[$field] = $val;
		return $val;
	}
	
	
	private function setAttachmentField($field, $val) {
		Z_Core::debug("Setting attachment field $field to '$val'");
		switch ($field) {
			case 'mimeType':
				$field = 'mimeType';
				$fieldCap = 'MIMEType';
				break;
			
			case 'linkMode':
			case 'charset':
			case 'storageModTime':
			case 'storageHash':
			case 'path':
			case 'filename':
			case 'lastRead':
				$fieldCap = ucwords($field);
				break;
				
			default:
				trigger_error("Invalid attachment field $field", E_USER_ERROR);
		}
		
		// Clean value
		switch ($field) {
			// Default to string
			case 'mimeType':
			case 'charset':
			case 'path':
			case 'filename':
				if (!$val) {
					$val = '';
				}
				break;
			
			case 'linkMode':
				if (is_numeric($val)) {
					$val = Zotero_Attachments::linkModeNumberToName($val);
				}
				// Validate
				else {
					Zotero_Attachments::linkModeNameToNumber($val);
				}
				break;
			
			// Default to null
			case 'storageModTime':
			case 'storageHash':
			case 'lastRead':
				if (!$val) {
					$val = null;
				}
				break;
		}
		
		if (!$this->isAttachment()) {
			trigger_error("attachment$fieldCap can only be set for attachment items", E_USER_ERROR);
		}
		
		$linkMode = $this->getAttachmentLinkMode();
		
		if ($linkMode == "linked_file" && Zotero_Libraries::getType($this->libraryID) != 'user') {
			throw new Exception(
				"Linked files can only be added to user libraries", Z_ERROR_INVALID_INPUT
			);
		}
		
		if ($field == 'filename') {
			if ($linkMode == "linked_url") {
				throw new Exception("Linked URLs cannot have filenames");
			}
			else if ($linkMode == "linked_file") {
				throw new Exception("Cannot change filename for linked file");
			}
			
			// Reject a leaked directory path (likely from some plugin) -- a forward slash
			// (never valid in a filename) or a Windows absolute path (drive-letter or UNC
			// prefix). A bare backslash can't be distinguished from a legal filename character
			// (LaTeX, etc.), so it's left alone.
			if (strpos($val, '/') !== false
					|| preg_match('#^[a-zA-Z]:[\\\\/]#', $val)
					|| substr($val, 0, 2) == '\\\\') {
				throw new Exception(
					"Stored-file filename '$val' cannot contain a directory path", Z_ERROR_INVALID_INPUT
				);
			}
			
			$field = 'path';
			$fieldCap = 'Path';
			$val = 'storage:' . Zotero_Attachments::encodeRelativeDescriptorString($val);
		}
		
		/*if (!is_int($val) && !$val) {
			$val = '';
		}*/
		
		$fieldName = 'attachment' . $fieldCap;
		
		if ($val === $this->$fieldName) {
			return;
		}
		
		// Don't allow changing of existing linkMode
		if ($field == 'linkMode' && $this->$fieldName !== null) {
			throw new Exception("Cannot change existing linkMode for item "
				. $this->libraryID . "/" . $this->key);
		}
		
		$this->changed['attachmentData'][$field] = true;
		$this->attachmentData[$field] = $val;
	}
	
	
	public function getLastPageIndexSettingKey() {
		if (!$this->isFileAttachment()) {
			throw new Exception("getLastPageIndexSettingKey() can only be called on file attachments");
		}
		$libraryType = Zotero_Libraries::getType($this->libraryID);
		$key = 'lastPageIndex_';
		switch ($libraryType) {
			case 'user':
				$key .= 'u';
				break;
			
			case 'group':
				$key .= 'g' . Zotero_Libraries::getLibraryTypeID($this->libraryID);
				break;
			
			default:
				throw new Exception("Can't get last page index key for $libraryType item");
		}
		$key .= "_" . $this->key;
		return $key;
	}
	
	
	/**
	* Returns an array of attachment itemIDs that have this item as a source,
	* or FALSE if none
	**/
	public function getAttachments() {
		if ($this->isAttachment()) {
			throw new Exception("getAttachments() cannot be called on attachment items");
		}
		
		if (!$this->id) {
			return false;
		}
		
		$sql = "SELECT itemID FROM items NATURAL JOIN itemAttachments WHERE sourceItemID=?";
		
		// TODO: reimplement sorting by title using values from MongoDB?
		
		/*
		if (Zotero.Prefs.get('sortAttachmentsChronologically')) {
			sql +=  " ORDER BY dateAdded";
			return Zotero.DB.columnQuery(sql, this.id);
		}
		*/
		
		$itemIDs = Zotero_DB::columnQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
		if (!$itemIDs) {
			return array();
		}
		return $itemIDs;
	}
	
	
	/**
	 * Get the first attachment in the order given by Zotero_Items::getBestAttachmentIDs()
	 *
	 * @return {Zotero.Item|FALSE} - Attachment item or FALSE if none
	 */
	public function getBestAttachment() {
		if (!$this->isRegularItem()) {
			throw new Exception("getBestAttachment() can only be called on regular items");
		}
		if (isset($this->bestAttachment)) {
			return $this->bestAttachment;
		}
		$itemIDs = Zotero_Items::getBestAttachmentIDs($this->libraryID, [$this->id])[$this->id] ?? [];
		return $itemIDs ? Zotero_Items::get($this->libraryID, $itemIDs[0]) : false;
	}
	
	
	/**
	 * Get the file associated with this attachment
	 *
	 * @return array|false - See Zotero_Storage::getFilesByItemIDs(), or false if there's no file
	 */
	public function getStorageFile() {
		if (isset($this->storageFile)) {
			return $this->storageFile;
		}
		return Zotero_Storage::getFilesByItemIDs($this->libraryID, [$this->id])[$this->id] ?? false;
	}
	
	
	//
	// Annotation methods
	//
	private function getAnnotationField($field) {
		if (!$this->isAnnotation()) {
			throw new Exception("getAnnotationField() can only called on annotation items");
		}
		
		$fieldFull = 'annotation' . ucwords($field);
		
		if ($this->annotationData[$field] !== null) {
			if (!isset($this->dataSources['annotation.' . $field])) {
				$this->dataSources['annotation.' . $field] = 'memory';
			}
			return $this->annotationData[$field];
		}

		if (!$this->id) {
			return null;
		}

		$row = $this->getDBRow('itemAnnotations');
		$value = $row ? $row[$field] : false;
		$this->dataSources['annotation.' . $field] = 'db';
		if ($value === false) {
			$value = '';
		}
		
		switch ($field) {
			case 'color':
				// Add '#' to hex color
				if (preg_match('/^[0-9a-z]{6}$/', $value)) {
					$value = '#' . $value;
				}
				break;
			
			/*case 'position':
				$value = json_decode($value, true);
				break;*/
		}
		
		$this->annotationData[$field] = $value;
		return $value;
	}
	
	private function setAnnotationField($field, $val) {
		$fieldFull = 'annotation' . ucwords($field);
		
		Z_Core::debug("Setting annotation field $field to " . json_encode($val));
		switch ($field) {
			case 'type':
				switch ($val) {
					case 'highlight':
					case 'note':
					case 'image':
					case 'ink':
					case 'underline':
					case 'text':
						break;
					
					default:
						throw new Exception(
							"annotationType must be 'highlight', 'note', 'image', 'text', or 'ink'",
							Z_ERROR_INVALID_INPUT
						);
				}
				break;
			
			case 'color':
				if ($val && !preg_match('/^#[0-9a-z]{6}$/', $val)) {
					throw new Exception(
						"annotationColor must be a hex color (e.g., '#FF0000')",
						Z_ERROR_INVALID_INPUT
					);
				}
				break;
			
			case 'sortIndex':
				$parentItem = Zotero_Items::get($this->_libraryID, $this->getSource());
				if ($parentItem->isPDFAttachment()) {
					if (!preg_match('/^\d{5}\|\d{6}\|\d{5}$/', $val)) {
						throw new Exception("Invalid sortIndex '$val'", Z_ERROR_INVALID_INPUT);
					}
				}
				else if ($parentItem->isEPUBAttachment()) {
					if (!preg_match('/^\d{5}\|\d{8}$/', $val)) {
						throw new Exception("Invalid sortIndex '$val' for EPUB annotation", Z_ERROR_INVALID_INPUT);
					}
				}
				else if ($parentItem->isHTMLAttachment()) {
					if (!preg_match('/^\d{7,8}$/', $val)) {
						throw new Exception("Invalid sortIndex '$val' for HTML annotation", Z_ERROR_INVALID_INPUT);
					}
				}
				break;
			
			case 'authorName':
			case 'text':
			case 'comment':
			case 'pageLabel':
			case 'position':
				if (!is_string($val)) {
					throw new Exception("$fieldFull must be a string", Z_ERROR_INVALID_INPUT);
				}
				// Check annotationText length
				if ($field == 'text') {
					$val = mb_substr($val, 0, Zotero_Items::$maxAnnotationTextLength);
				}
				// Check annotationPageLabel length
				if ($field == 'pageLabel' && strlen($val) > Zotero_Items::$maxAnnotationPageLabelLength) {
					throw new Exception(
						// TODO: Restore once output isn't HTML-encoded
						//"Annotation page label '" . mb_substr($val, 0, 50) . "…' is too long",
						"Annotation page label is too long for attachment " . $this->getSourceKey(),
						// TEMP: Return 400 until client can handle a specified annotation item,
						// either by selecting the parent attachment or displaying annotation items
						// in the items list
						//Z_ERROR_FIELD_TOO_LONG
						Z_ERROR_INVALID_INPUT
					);
				}
				// Check annotationPosition length
				if ($field == 'position' && strlen($val) > Zotero_Items::$maxAnnotationPositionLength) {
					throw new Exception(
						// TODO: Restore once output isn't HTML-encoded
						//"Annotation position '" . mb_substr($val, 0, 50) . "…' is too long",
						"Annotation position is too long for attachment " . $this->getSourceKey(),
						// TEMP: Return 400 until client can handle a specified annotation item,
						// either by selecting the parent attachment or displaying annotation items
						// in the items list
						//Z_ERROR_FIELD_TOO_LONG
						Z_ERROR_INVALID_INPUT
					);
				}
				break;
				
			default:
				trigger_error("Invalid annotation field '$field'", E_USER_ERROR);
		}
		
		if (!$this->isAnnotation()) {
			trigger_error("$fieldFull can only be set for annotation items", E_USER_ERROR);
		}
		
		$current = $this->$fieldFull;
		
		if ($val === $current) {
			return;
		}
		
		if ($field == 'type') {
			$interchangeable = ['highlight', 'underline'];
			if ($current
					&& $val !== $current
					&& !(in_array($current, $interchangeable) && in_array($val, $interchangeable))) {
				throw new Exception(
					"Cannot change existing annotationType for item $this->libraryKey",
					Z_ERROR_INVALID_INPUT
				);
			}
		}
		
		$this->changed['annotationData'][$field] = true;
		$this->annotationData[$field] = $val;
	}
	
	
	/**
	 * Get the first line of the annotation for display in the items list
	 *
	 * Note: Annotation titles can also come from Zotero.Items.cacheFields()!
	 * TODO: Implement caching
	 *
	 * @return	{String}
	 */
	public function getAnnotationTitle() {
		if (!$this->isAnnotation()) {
			throw ("getAnnotationTitle() can only be called on annotations");
		}
		
		if ($this->annotationTitle !== null) {
			return $this->annotationTitle;
		}
		
		if (!$this->id) {
			return '';
		}
		
		$sql = "SELECT COALESCE(NULLIF(text, ''), comment) FROM itemAnnotations WHERE itemID=?";
		$title = Zotero_DB::valueQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
		
		$this->annotationTitle = $title ? $title : '';
		return $this->annotationTitle;
	}
	
	
	/**
	 * Returns an array of annotation itemIDs that have this item as a parent or FALSE if none
	 */
	public function getAnnotations() {
		if (!$this->isFileAttachment()) {
			throw new Exception("getAnnotations() can only be called on file attachments");
		}
		
		if (!$this->id) {
			return false;
		}
		
		$sql = "SELECT itemID FROM items NATURAL JOIN itemAnnotations WHERE parentItemID=?";
		$itemIDs = Zotero_DB::columnQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
		if (!$itemIDs) {
			return [];
		}
		return $itemIDs;
	}
	
	
	/**
	 * Returns number of child annotations of an attachment
	 *
	 * @param	{Boolean}	includeTrashed		Include trashed child items in count
	 * @return	{Integer}
	 */
	public function numAnnotations($includeTrashed=false) {
		if (!$this->isFileAttachment()) {
			throw new Exception("numAnnotations() can only be called on file attachments");
		}
		
		if (!$this->id) {
			return 0;
		}
		
		if (!isset($this->numAnnotations)) {
			$sql = "SELECT COUNT(*) FROM itemAnnotations WHERE parentItemID=?";
			$this->numAnnotations = (int) Zotero_DB::valueQuery(
				$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
			);
		}
		
		$deleted = 0;
		if ($includeTrashed) {
			$sql = "SELECT COUNT(*) FROM itemAnnotations WHERE parentItemID=? AND
					itemID IN (SELECT itemID FROM deletedItems)";
			$deleted = (int) Zotero_DB::valueQuery(
				$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
			);
		}
		
		return $this->numAnnotations + $deleted;
	}
	
	
	public function incrementAnnotationCount() {
		$this->numAnnotations++;
	}
	
	
	public function decrementAnnotationCount() {
		$this->numAnnotations--;
	}
	
	
	//
	// Methods dealing with tags
	//
	// save() is not required for tag functions
	//
	public function numTags() {
		if (!$this->id) {
			return 0;
		}
		
		$sql = "SELECT COUNT(*) FROM itemTags WHERE itemID=?";
		return (int) Zotero_DB::valueQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
	}
	
	
	/**
	 * Returns all tags assigned to an item
	 *
	 * @return	array			Array of Zotero.Tag objects
	 */
	public function getTags($asIDs=false) {
		if (!$this->id) {
			return array();
		}
		
		$tagIDs = $this->tagIDs;
		if ($tagIDs === null) {
			// Keep the order in sync with Zotero_Items::preloadUncachedResponseData()
			$sql = "SELECT tagID FROM tags JOIN itemTags USING (tagID)
					WHERE itemID=? ORDER BY name, tagID";
			$tagIDs = Zotero_DB::columnQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
		}
		if (!$tagIDs) {
			return array();
		}
		
		if ($asIDs) {
			return $tagIDs;
		}
		
		$tagObjs = array();
		foreach ($tagIDs as $tagID) {
			$tag = Zotero_Tags::get($this->libraryID, $tagID, true);
			$tagObjs[] = $tag;
		}
		return $tagObjs;
	}
	
	
	/**
	 * Updates the tags associated with an item
	 *
	 * @param array $newTags Array of objects with properties 'tag' and 'type'
	 */
	public function setTags($newTags) {
		if (!$this->loaded['tags']) {
			$this->loadTags();
		}
		
		// Ignore empty tags
		$newTags = array_filter($newTags, function ($tag) {
			if (is_string($tag)) {
				return trim($tag) !== "";
			}
			return trim($tag->tag) !== "";
		});
		
		if (!$newTags && !$this->tags) {
			return false;
		}
		
		$this->storePreviousData('tags');
		$this->tags = [];
		foreach ($newTags as $newTag) {
			$obj = new stdClass;
			// Allow the passed array to contain either strings or objects
			if (is_string($newTag)) {
				$obj->name = trim($newTag);
				$obj->type = 0;
			}
			else {
				$obj->name = trim($newTag->tag);
				$obj->type = (int) (isset($newTag->type) ? $newTag->type : 0);
			}
			$this->tags[] = $obj;
		}
		$this->changed['tags'] = true;
	}
	
	
	//
	// Methods dealing with collections
	//
	public function numCollections() {
		if (!$this->loaded['collections']) {
			$this->loadCollections();
		}
		return sizeOf($this->collections);
	}
	
	
	/**
	 * Returns all collections the item is in
	 *
	 * @param boolean [$asKeys=false] Return collection keys instead of collection objects
	 * @return array Array of Zotero_Collection objects, or keys if $asKeys=true
	 */
	public function getCollections($asKeys=false) {
		if (!$this->loaded['collections']) {
			$this->loadCollections();
		}
		if ($asKeys) {
			return $this->collections;
		}
		return array_map(function ($key) {
			return Zotero_Collections::getByLibraryAndKey(
				$this->libraryID, $key, true
			);
		}, $this->collections);
	}
	
	
	/**
	 * Updates the collections an item is in
	 *
	 * @param array $newCollections Array of new collection keys to set
	 */
	public function setCollections($collectionKeys=[]) {
		if (!$this->loaded['collections']) {
			$this->loadCollections();
		}
		
		if ((!$this->collections && !$collectionKeys) ||
				(!Zotero_Utilities::arrayDiffFast($this->collections, $collectionKeys) &&
				!Zotero_Utilities::arrayDiffFast($collectionKeys, $this->collections))) {
			Z_Core::debug("Collections have not changed for item $this->id");
			return;
		}
		
		$this->storePreviousData('collections');
		$this->collections = array_unique($collectionKeys);
		$this->changed['collections'] = true;
	}
	
	
	public function toHTML(bool $asSimpleXML, $requestParams) {
		$html = new SimpleXMLElement('<table/>');
		
		/*
		// Title
		$tr = $html->addChild('tr');
		$tr->addAttribute('class', 'title');
		$tr->addChild('th', Zotero_ItemFields::getLocalizedString('title'));
		$tr->addChild('td', htmlspecialchars($item->getDisplayTitle(true)));
		*/
		
		// Item type
		Zotero_Atom::addHTMLRow(
			$html,
			"itemType",
			Zotero_ItemFields::getLocalizedString('itemType'),
			Zotero_ItemTypes::getLocalizedString($this->itemTypeID)
		);
		
		// Creators
		$creators = $this->getCreators();
		if ($creators) {
			$displayText = '';
			foreach ($creators as $creator) {
				// Two fields
				if ($creator['ref']->fieldMode == 0) {
					$displayText = $creator['ref']->firstName . ' ' . $creator['ref']->lastName;
				}
				// Single field
				else if ($creator['ref']->fieldMode == 1) {
					$displayText = $creator['ref']->lastName;
				}
				else {
					// TODO
				}
				
				Zotero_Atom::addHTMLRow(
					$html,
					"creator",
					Zotero_CreatorTypes::getLocalizedString($creator['creatorTypeID']),
					trim($displayText)
				);
			}
		}
		
		$primaryFields = array();
		$fields = array_merge($primaryFields, $this->getUsedFields());
		
		foreach ($fields as $field) {
			if (Zotero_Items::isPrimaryField($field)) {
				$fieldName = $field;
			}
			else {
				$fieldName = Zotero_ItemFields::getName($field);
			}
			
			// Skip certain fields
			switch ($fieldName) {
				case '':
				case 'userID':
				case 'libraryID':
				case 'key':
				case 'itemTypeID':
				case 'itemID':
				case 'title':
				case 'serverDateModified':
				case 'version':
					continue 2;
			}
			
			if (Zotero_ItemFields::isFieldOfBase($fieldName, 'title')) {
				continue;
			}
			
			$localizedFieldName = Zotero_ItemFields::getLocalizedString($field);
			
			$value = $this->getField($field);
			$value = trim($value);
			
			// Skip empty fields
			if (!$value) {
				continue;
			}
			
			$fieldText = '';
			
			// Shorten long URLs manually until Firefox wraps at ?
			// (like Safari) or supports the CSS3 word-wrap property
			if (false && preg_match("'https?://'", $value)) {
				$fieldText = $value;
				
				$firstSpace = strpos($value, ' ');
				// Break up long uninterrupted string
				if (($firstSpace === false && strlen($value) > 29) || $firstSpace > 29) {
					$stripped = false;
					
					/*
					// Strip query string for sites we know don't need it
					for each(var re in _noQueryStringSites) {
						if (re.test($field)){
							var pos = $field.indexOf('?');
							if (pos != -1) {
								fieldText = $field.substr(0, pos);
								stripped = true;
							}
							break;
						}
					}
					*/
					
					if (!$stripped) {
						// Add a line-break after the ? of long URLs
						//$fieldText = str_replace($field.replace('?', "?<ZOTEROBREAK/>");
						
						// Strip query string variables from the end while the
						// query string is longer than the main part
						$pos = strpos($fieldText, '?');
						if ($pos !== false) {
							while ($pos < (strlen($fieldText) / 2)) {
								$lastAmp = strrpos($fieldText, '&');
								if ($lastAmp === false) {
									break;
								}
								$fieldText = substr($fieldText, 0, $lastAmp);
								$shortened = true;
							}
							// Append '&...' to the end
							if ($shortened) {
								 $fieldText .= "&…";
							}
						}
					}
				}
				
				if ($field == 'url') {
					$linkContainer = new SimpleXMLElement("<container/>");
					$linkContainer->a = $value;
					$linkContainer->a['href'] = $fieldText;
				}
			}
			// Remove SQL date from multipart dates
			// (e.g. '2006-00-00 Summer 2006' becomes 'Summer 2006')
			else if ($fieldName == 'date') {
				$fieldText = $value;
			}
			// Convert dates to local format
			else if ($fieldName == 'accessDate' || $fieldName == 'dateAdded' || $fieldName == 'dateModified') {
				//$date = Zotero.Date.sqlToDate($field, true)
				$date = $value;
				//fieldText = escapeXML(date.toLocaleString());
				$fieldText = $date;
			}
			else {
				$fieldText = $value;
			}
			
			if (isset($linkContainer)) {
				$tr = Zotero_Atom::addHTMLRow($html, $fieldName, $localizedFieldName, "", true);
				
				$tdNode = dom_import_simplexml($tr->td);
				$linkNode = dom_import_simplexml($linkContainer->a);
				$importedNode = $tdNode->ownerDocument->importNode($linkNode, true);
				$tdNode->appendChild($importedNode);
				unset($linkContainer);
			}
			else {
				Zotero_Atom::addHTMLRow($html, $fieldName, $localizedFieldName, $fieldText);
			}
		}
		
		if ($this->isNote() || $this->isAttachment()) {
			$note = $this->getNote(true);
			if ($note) {
				$tr = Zotero_Atom::addHTMLRow($html, "note", "Note", "", true);
				
				try {
					$noteXML = @new SimpleXMLElement("<td>" . $note . "</td>");
					$trNode = dom_import_simplexml($tr);
					$tdNode = $trNode->getElementsByTagName("td")->item(0);
					$noteNode = dom_import_simplexml($noteXML);
					$importedNode = $trNode->ownerDocument->importNode($noteNode, true);
					$trNode->replaceChild($importedNode, $tdNode);
					unset($noteXML);
				}
				catch (Exception $e) {
					// Store non-HTML notes as <pre>
					$tr->td->pre = $note;
				}
			}
		}
		
		if ($this->isAttachment()) {
			Zotero_Atom::addHTMLRow(
				$html,
				"linkMode",
				"Link Mode",
				// TODO: Stop returning number
				Zotero_Attachments::linkModeNameToNumber($this->attachmentLinkMode)
			);
			Zotero_Atom::addHTMLRow($html, "mimeType", "MIME Type", $this->attachmentMIMEType);
			Zotero_Atom::addHTMLRow($html, "charset", "Character Set", $this->attachmentCharset);
			
			// TODO: get from a constant
			/*if ($this->attachmentLinkMode != 3) {
				$doc->addField('path', $this->attachmentPath);
			}*/
		}
		
		if ($this->getDeleted()) {
			Zotero_Atom::addHTMLRow($html, "deleted", "Deleted", "Yes");
		}
		
		if (!$requestParams['publications'] && $this->getPublications() ) {
			Zotero_Atom::addHTMLRow($html, "publications", "In My Publications", "Yes");
		}
		
		if ($asSimpleXML) {
			return $html;
		}
		
		return str_replace('<?xml version="1.0"?>', '', $html->asXML());
	}
	
	
	/**
	 * Get some uncached properties used by JSON and Atom
	 */
	public function getUncachedResponseProps($requestParams, Zotero_Permissions $permissions) {
		$parent = $this->getSource();
		$isRegularItem = !$parent && $this->isRegularItem();
		$bestAttachmentDetails = false;
		$downloadDetails = false;
		if ($isRegularItem) {
			if ($requestParams['publications']) {
				$numChildren = $this->numPublicationsChildren();
			}
			else if ($permissions->canAccess($this->libraryID, 'notes')) {
				$numChildren = $this->numChildren();
			}
			else {
				$numChildren = $this->numAttachments();
			}
			
			if ($requestParams['publications'] || $permissions->canAccess($this->libraryID, 'files')) {
				$bestAttachment = $this->getBestAttachment();
				if ($bestAttachment) {
					$dd = Zotero_Storage::getDownloadDetails($bestAttachment);
					if ($dd) {
						$bestAttachmentDetails = [
							'key' => Zotero_API::getItemURI($bestAttachment),
							'type' => 'application/json',
							'attachmentType' => $bestAttachment->attachmentContentType
						];
						$bestAttachmentDetails['attachmentSize'] = $dd['size'] ?? false;
					}
				}
			}
		}
		else {
			if ($this->isNote()
					// Annotations depend on note permissions
					|| ($this->isPDFAttachment() && $permissions->canAccess($this->libraryID, 'notes'))) {
				$numChildren = $this->numChildren();
			}
			else {
				$numChildren = false;
			}
			
			if ($requestParams['publications'] || $permissions->canAccess($this->libraryID, 'files')) {
				$downloadDetails = Zotero_Storage::getDownloadDetails($this);
				// Link to publications download URL in My Publications
				if ($downloadDetails && $requestParams['publications']) {
					$downloadDetails['url'] = str_replace("/items/", "/publications/items/", $downloadDetails['url']);
				}
			}
		}
		
		return [
			"bestAttachmentDetails" => $bestAttachmentDetails,
			"numChildren" => $numChildren,
			"downloadDetails" => $downloadDetails
		];
	}
	
	
	/**
	 * Get the memcached key for this item's response JSON
	 *
	 * @param array $requestParams
	 * @param array $props - Properties from getUncachedResponseProps()
	 * @return string
	 */
	public function getResponseJSONCacheKey(array $requestParams, array $props) {
		$bestAttachmentDetails = $props['bestAttachmentDetails'];
		$downloadDetails = $props['downloadDetails'];
		
		$libraryType = Zotero_Libraries::getType($this->libraryID);
		
		// Any query parameters that have an effect on an individual item's response JSON
		// need to be added here
		$allowedParams = [
			'include',
			'style',
			'css',
			'locale',
			'linkwrap',
			'publications',
		];
		$cachedParams = Z_Array::filterKeys($requestParams, $allowedParams);
		$effectiveSchemaVersion = \Zotero\Schema::getEffectiveVersion(
			$requestParams['schemaVersion'] ?? null
		);

		$cacheVersion = 8;
		return "jsonEntry_" . $this->libraryID . "/" . $this->id . "_"
			. md5(
				$this->version
				. json_encode($cachedParams)
				. ($bestAttachmentDetails ? json_encode($bestAttachmentDetails) : '')
				. ($downloadDetails ? json_encode($downloadDetails) : '')
				// For groups, include the group WWW URL, which can change
				. ($libraryType == 'group' ? Zotero_URI::getItemURI($this, true) : '')
			)
			. "_" . $requestParams['v']
			// For schema changes (new/reordered fields)
			. "_" . \Zotero\Schema::getVersion()
			// For client-requested schema version (field visibility)
			. "_" . $effectiveSchemaVersion
			// For code-based changes
			. "_" . $cacheVersion
			// For data-based changes
			. (isset(Z_CONFIG::$CACHE_VERSION_RESPONSE_JSON_ITEM)
				? "_" . Z_CONFIG::$CACHE_VERSION_RESPONSE_JSON_ITEM
				: "")
			// If there's bib content, include the bib cache version
			. ((in_array('bib', $requestParams['include'])
					&& isset(Z_CONFIG::$CACHE_VERSION_BIB))
				? "_" . Z_CONFIG::$CACHE_VERSION_BIB
				: "");
	}
	
	
	/**
	 * @param array $requestParams
	 * @param Zotero_Permissions $permissions
	 * @param array|null $sharedData - Data retrieved for multiple items at once, keyed by type and then
	 *     by libraryID/key. 'cachedJSON' is from Zotero_Items::getCachedResponseJSON().
	 */
	public function toResponseJSON(array $requestParams, Zotero_Permissions $permissions, $sharedData=null) {
		$t = microtime(true);
		
		if (!$this->loaded['primaryData']) {
			$this->loadPrimaryData();
		}
		if (!$this->loaded['itemData']) {
			$this->loadItemData();
		}
		
		// Uncached stuff or parts of the cache key
		$version = $this->version;
		$parent = $this->getSource();
		$isRegularItem = !$parent && $this->isRegularItem();
		$isPublications = $requestParams['publications'];
		
		$shared = $sharedData['cachedJSON'][$this->libraryID . "/" . $this->key] ?? null;
		if ($shared) {
			['props' => $props, 'cacheKey' => $cacheKey, 'json' => $cached] = $shared;
		}
		else {
			$props = $this->getUncachedResponseProps($requestParams, $permissions);
			$cacheKey = $this->getResponseJSONCacheKey($requestParams, $props);
			$cached = Z_Core::$MC->get($cacheKey);
		}
		$bestAttachmentDetails = $props['bestAttachmentDetails'];
		$downloadDetails = $props['downloadDetails'];
		$numChildren = $props['numChildren'];
		
		if ($cached) {
			if ($isRegularItem
					|| $this->isNote()
					|| $this->isPDFAttachment()) {
				$cached['meta']->numChildren = $numChildren;
			}

			// Deleting a collection removes items from it without bumping their
			// versions, so always refresh
			if (isset($cached['data']['collections'])) {
				$cached['data']['collections'] = $this->getCollections(true);
			}

			// Relations are bidirectional -- adding a relation to item B makes it
			// visible on item A without bumping A's version -- so always refresh
			if (isset($cached['data']['relations'])) {
				$cached['data']['relations'] = $this->getRelations();
			}

			// invalidProp is excluded from the cache since it depends on the raw
			// schemaVersion, not effectiveSchemaVersion
			if ($this->needsInvalidProp($requestParams['schemaVersion'])) {
				$cached['data']['invalidProp'] = 1;
			}

			// Username can change without item version bumping, so refresh
			// the alternate link
			if (isset($cached['links']['alternate'])) {
				$cached['links']['alternate']['href'] = Zotero_URI::getItemURI($this, true);
			}

			// Update mutable user profile data (username, name) on cached copy,
			// while preserving IDs for mismatch detection
			if (!empty($cached['meta']->createdByUser)) {
				$freshUser = Zotero_Users::toJSON($cached['meta']->createdByUser['id']);
				$cached['meta']->createdByUser['username'] = $freshUser['username'];
				$cached['meta']->createdByUser['name'] = $freshUser['name'];
				$cached['meta']->createdByUser['links'] = $freshUser['links'];
			}
			if (!empty($cached['meta']->lastModifiedByUser)) {
				$freshUser = Zotero_Users::toJSON($cached['meta']->lastModifiedByUser['id']);
				$cached['meta']->lastModifiedByUser['username'] = $freshUser['username'];
				$cached['meta']->lastModifiedByUser['name'] = $freshUser['name'];
				$cached['meta']->lastModifiedByUser['links'] = $freshUser['links'];
			}

			StatsD::timing("api.items.itemToResponseJSON.cached", (microtime(true) - $t) * 1000);
			StatsD::increment("memcached.items.itemToResponseJSON.hit");

			// When serving from cache, return early unless we're doing a periodic comparison
			if (!empty(Z_CONFIG::$CACHE_ENABLED_ITEM_RESPONSE_JSON)
					&& !Z_Core::probability(100)) {
				// Keep in sync with 'library' assignment below
				$cached['library'] = Zotero_Libraries::toJSON($this->libraryID);
				unset($cached['_cachedBy']);
				// lastRead is cached client-neutrally; omit it for clients that don't support it
				if (isset($cached['data']['lastRead'])
						&& !$this->lastReadVisibleToClient($requestParams['schemaVersion'] ?? null)) {
					unset($cached['data']['lastRead']);
				}
				return $cached;
			}
		}
		
		
		$json = [
			'key' => $this->key,
			'version' => $version,
			'library' => new stdClass()
		];
		
		$url = Zotero_API::getItemURI($this);
		if ($isPublications) {
			$url = str_replace("/items/", "/publications/items/", $url);
		}
		$json['links'] = [
			'self' => [
				'href' => $url,
				'type' => 'application/json'
			],
			'alternate' => [
				'href' => Zotero_URI::getItemURI($this, true),
				'type' => 'text/html'
			]
		];
		
		if ($bestAttachmentDetails) {
			$details = $bestAttachmentDetails;
			$json['links']['attachment'] = [
				'href' => $details['key']
			];
			if (!empty($details['type'])) {
				$json['links']['attachment']['type'] = $details['type'];
			}
			if (!empty($details['attachmentType'])) {
				$json['links']['attachment']['attachmentType'] = $details['attachmentType'];
			}
			if (!empty($details['attachmentSize'])) {
				$json['links']['attachment']['attachmentSize'] = $details['attachmentSize'];
			}
		}
		
		if ($parent) {
			$parentItem = Zotero_Items::get($this->libraryID, $parent);
			$url = Zotero_API::getItemURI($parentItem);
			if ($isPublications) {
				$url = str_replace("/items/", "/publications/items/", $url);
			}
			$json['links']['up'] = [
				'href' => $url,
				'type' => 'application/json'
			];
		}
		
		// If appropriate permissions and the file is stored in ZFS, get file request link
		if ($downloadDetails) {
			$details = $downloadDetails;
			$type = $this->attachmentMIMEType;
			if ($type) {
				$json['links']['enclosure'] = [
					'type' => $type
				];
			}
			$json['links']['enclosure']['href'] = $details['url'];
			if (!empty($details['filename'])) {
				$json['links']['enclosure']['title'] = $details['filename'];
			}
			if (isset($details['size'])) {
				$json['links']['enclosure']['length'] = $details['size'];
			}
		}
		
		// 'meta'
		$json['meta'] = new stdClass;
		
		if (Zotero_Libraries::getType($this->libraryID) == 'group') {
			$createdByUserID = $this->createdByUserID;
			$lastModifiedByUserID = $this->lastModifiedByUserID;
			
			if ($createdByUserID) {
				try {
					$json['meta']->createdByUser = Zotero_Users::toJSON($createdByUserID);
				}
				// If user no longer exists, this will fail
				catch (Exception $e) {
					if (Zotero_Users::exists($createdByUserID)) {
						throw $e;
					}
				}
			}
			
			if ($lastModifiedByUserID && $lastModifiedByUserID != $createdByUserID) {
				try {
					$json['meta']->lastModifiedByUser = Zotero_Users::toJSON($lastModifiedByUserID);
				}
				// If user no longer exists, this will fail
				catch (Exception $e) {
					if (Zotero_Users::exists($lastModifiedByUserID)) {
						throw $e;
					}
				}
			}
		}
		
		if ($isRegularItem) {
			$val = $this->getCreatorSummary();
			if ($val !== '') {
				$json['meta']->creatorSummary = $val;
			}
			
			$val = $this->getField('date', true, true, true);
			if ($val !== '') {
				$sqlDate = Zotero_Date::multipartToSQL($val);
				if (substr($sqlDate, 0, 4) !== '0000') {
					$json['meta']->parsedDate = Zotero_Date::sqlToISO8601($sqlDate);
				}
			}
		}
		
		if ($isRegularItem
				|| $this->isNote()
				|| $this->isPDFAttachment()) {
			$json['meta']->numChildren = $numChildren;
		}
		
		// 'include'
		$include = $requestParams['include'];
		
		foreach ($include as $type) {
			if ($type == 'html') {
				$json[$type] = trim($this->toHTML(false, $requestParams));
			}
			else if ($type == 'citation') {
				if (isset($sharedData[$type][$this->libraryID . "/" . $this->key])) {
					$html = $sharedData[$type][$this->libraryID . "/" . $this->key];
				}
				else {
					if ($sharedData !== null) {
						//error_log("Citation not found in sharedData -- retrieving individually");
					}
					$html = Zotero_Cite::getCitationFromCiteServer($this, $requestParams);
				}
				$json[$type] = $html;
			}
			else if ($type == 'bib') {
				if (isset($sharedData[$type][$this->libraryID . "/" . $this->key])) {
					$html = $sharedData[$type][$this->libraryID . "/" . $this->key];
				}
				else {
					if ($sharedData !== null) {
						//error_log("Bibliography not found in sharedData -- retrieving individually");
					}
					$html = Zotero_Cite::getBibliographyFromCitationServer([$this], $requestParams);
					
					// Strip prolog
					$html = preg_replace('/^<\?xml.+\n/', "", $html);
					$html = trim($html);
				}
				$json[$type] = $html;
			}
			else if ($type == 'data') {
				$json[$type] = $this->toJSON(true, $requestParams, true);
			}
			else if ($type == 'csljson') {
				$json[$type] = $this->toCSLItem();
			}
			else if (in_array($type, Zotero_Translate::$exportFormats)) {
				$exportParams = $requestParams;
				$exportParams['format'] = $type;
				$export = Zotero_Translate::doExport([$this], $exportParams);
				$json[$type] = $export['body'];
				unset($export);
			}
		}
		
		// Compare cached vs fresh to validate cache correctness.
		if ($cached) {
			// Extract and strip diagnostic info before comparison
			$cachedBy = $cached['_cachedBy'] ?? null;
			$cachedCmp = $cached;
			$uncachedCmp = $json;
			unset($cachedCmp['_cachedBy']);
			// Strip invalidProp from both copies before comparing, since it's excluded from the
			// cache and re-added on cache hit.
			unset($cachedCmp['data']['invalidProp']);
			unset($uncachedCmp['data']['invalidProp']);
			$cachedStr = Zotero_Utilities::formatJSON($cachedCmp);
			$uncachedStr = Zotero_Utilities::formatJSON($uncachedCmp);
			if ($cachedStr != $uncachedStr) {
				$shardID = Zotero_Shards::getByLibraryID($this->libraryID);
				$currentDbHost = Zotero_DB::getShardHost($shardID);
				$currentReadOnly = Zotero_DB::isReadOnly($shardID);
				$currentInstanceID = file_exists('/var/lib/cloud/data/instance-id')
					? trim(file_get_contents('/var/lib/cloud/data/instance-id'))
					: '?';

				// Header line with all metadata
				error_log("Cached JSON item entry does not match for "
					. $this->libraryID . "/" . $this->key
					. " [v_cached=" . ($cached['version'] ?? '?')
					. " v_uncached=" . ($json['version'] ?? '?') . "]"
					. " [shard=$shardID]"
					// Caching request info
					. " [cachedBy=" . ($cachedBy['method'] ?? '?')
						. " " . ($cachedBy['uri'] ?? '?')
						. " " . (isset($cachedBy['time']) ? date('H:i:s', (int)$cachedBy['time']) : '?') . "]"
					. " [cachedByHost=" . ($cachedBy['dbHost'] ?? '?') . "]"
					. " [cachedByReadOnly=" . (isset($cachedBy['readOnly']) ? ($cachedBy['readOnly'] ? 'Y' : 'N') : '?') . "]"
					. " [cachedByTxn=" . (isset($cachedBy['txn']) ? ($cachedBy['txn'] ? 'Y' : 'N') : '?') . "]"
					. " [cachedByInstance=" . ($cachedBy['instanceID'] ?? '?') . "]"
					. " [cachedByUA=" . ($cachedBy['ua'] ?? '?') . "]"
					. " [cachedBySrc=" . (isset($cachedBy['dataSources']) ? json_encode($cachedBy['dataSources']) : '?') . "]"
					// Current request info
					. " [currentMethod=" . ($_SERVER['REQUEST_METHOD'] ?? '?') . "]"
					. " [currentHost=$currentDbHost]"
					. " [currentReadOnly=" . ($currentReadOnly ? 'Y' : 'N') . "]"
					. " [currentTxn=" . (Zotero_DB::transactionInProgress() ? 'Y' : 'N') . "]"
					. " [currentInstance=$currentInstanceID]"
					. " [currentUA=" . ($_SERVER['HTTP_USER_AGENT'] ?? '?') . "]"
					. " [currentSrc=" . json_encode($this->dataSources) . "]"
				);

				// Log all differing lines
				$cachedLines = explode("\n", $cachedStr);
				$uncachedLines = explode("\n", $uncachedStr);
				$maxLines = max(count($cachedLines), count($uncachedLines));
				$diffCount = 0;
				for ($i = 0; $i < $maxLines; $i++) {
					$cl = $cachedLines[$i] ?? '<missing>';
					$ul = $uncachedLines[$i] ?? '<missing>';
					if ($cl !== $ul) {
						if ($diffCount == 0) {
							// Show context before first diff
							for ($j = max(0, $i - 3); $j < $i; $j++) {
								error_log("         " . $cachedLines[$j]);
							}
						}
						error_log("  cached:  " . $cl);
						error_log("  fresh:   " . $ul);
						$diffCount++;
						if ($diffCount >= 30) {
							error_log("  ... (truncated)");
							break;
						}
					}
				}

				// Log cached vs fresh tags if they differ
				$cachedTags = $cachedCmp['data']['tags'] ?? null;
				$freshTags = $uncachedCmp['data']['tags'] ?? null;
				if (json_encode($cachedTags) !== json_encode($freshTags)) {
					error_log("  cached_tags: " . json_encode($cachedTags));
					error_log("  fresh_tags: " . json_encode($freshTags));
				}

				// Direct reads from the current connection (replica or primary)
				// to compare with the in-memory object's data
				$dbHostAfterCheck = Zotero_DB::getShardHost($shardID);
				error_log("  dbHostForDirectReads: " . ($dbHostAfterCheck ?? 'null'));
				$sql = "SELECT version FROM items WHERE itemID=?";
				$dbVersion = Zotero_DB::valueQuery($sql, $this->id, $shardID);
				error_log("  db_version: " . ($dbVersion ?? 'null')
					. " (in-memory: " . $this->version . ")"
					. " [readSnapshotActive=" . (Zotero_DB::isReadSnapshotActive() ? 'Y' : 'N') . "]");

				if ($this->isAnnotation()) {
					$sql = "SELECT comment, position FROM itemAnnotations WHERE itemID=?";
					$row = Zotero_DB::rowQuery($sql, $this->id, $shardID);
					if ($row) {
						error_log("  db_annotationComment: " . mb_substr($row['comment'] ?? '', 0, 200));
						error_log("  db_annotationPosition: " . mb_substr($row['position'] ?? '', 0, 200));
					}
				}

				if ($this->isAttachment()) {
					$sql = "SELECT storageHash, storageModTime FROM itemAttachments WHERE itemID=?";
					$row = Zotero_DB::rowQuery($sql, $this->id, $shardID);
					if ($row) {
						error_log("  db_md5: " . ($row['storageHash'] ?? 'null'));
						error_log("  db_mtime: " . ($row['storageModTime'] ?? 'null'));
					}
				}

				// Creators from current connection
				$sql = "SELECT creatorID, creatorTypeID, orderIndex FROM itemCreators WHERE itemID=? ORDER BY orderIndex";
				$dbCreators = Zotero_DB::query($sql, $this->id, $shardID);
				error_log("  db_creators: " . json_encode($dbCreators ?: []));

				// Item data fields from current connection
				$sql = "SELECT fieldID, value FROM itemData WHERE itemID=?";
				$dbItemData = Zotero_DB::query($sql, $this->id, $shardID);
				$dbFields = [];
				if ($dbItemData) {
					foreach ($dbItemData as $row) {
						$dbFields[$row['fieldID']] = mb_substr($row['value'], 0, 100);
					}
				}
				error_log("  db_itemData: " . json_encode($dbFields));

				// Tags from current connection
				$sql = "SELECT T.name, IT.type FROM itemTags IT "
					. "JOIN tags T USING (tagID) WHERE IT.itemID=? ORDER BY T.name";
				$dbTags = Zotero_DB::query($sql, $this->id, $shardID);
				error_log("  db_tags: " . json_encode($dbTags ?: []));
			}
		}

		// Strip invalidProp before caching -- it depends on the raw schemaVersion,
		// which isn't part of the cache key
		$hadInvalidProp = isset($json['data']['invalidProp']);
		unset($json['data']['invalidProp']);

		// TEMP: Store diagnostic info in the cached entry for mismatch debugging
		$shardID = Zotero_Shards::getByLibraryID($this->libraryID);
		$json['_cachedBy'] = [
			'method' => $_SERVER['REQUEST_METHOD'] ?? '?',
			'time' => microtime(true),
			'uri' => $_SERVER['REQUEST_URI'] ?? '?',
			'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '?',
			'dataSources' => $this->dataSources,
			'dbHost' => Zotero_DB::getShardHost($shardID),
			'readOnly' => Zotero_DB::isReadOnly($shardID),
			'txn' => Zotero_DB::transactionInProgress(),
			'instanceID' => file_exists('/var/lib/cloud/data/instance-id')
				? trim(file_get_contents('/var/lib/cloud/data/instance-id'))
				: '?',
		];
		Z_Core::$MC->set($cacheKey, $json, 86400);
		unset($json['_cachedBy']);
		if (!$cached) {
			StatsD::timing("api.items.itemToResponseJSON.uncached", (microtime(true) - $t) * 1000);
			StatsD::increment("memcached.items.itemToResponseJSON.miss");
		}

		if ($hadInvalidProp) {
			$json['data']['invalidProp'] = 1;
		}

		// lastRead is cached client-neutrally above; omit it from this client's response
		// if the client doesn't support it
		if (isset($json['data']['lastRead'])
				&& !$this->lastReadVisibleToClient($requestParams['schemaVersion'] ?? null)) {
			unset($json['data']['lastRead']);
		}

		// Keep in sync with 'library' assignment in early return above
		$json['library'] = Zotero_Libraries::toJSON($this->libraryID);

		return $json;
	}
	
	
	public function toJSON($asArray=false, $requestParams=array(), $includeEmpty=false, $unformattedFields=false) {
		$schemaVersion = $requestParams['schemaVersion'] ?? null;
		$effectiveSchemaVersion = \Zotero\Schema::getEffectiveVersion($schemaVersion);
		$isCurrentSchemaVersion = \Zotero\Schema::getVersion() == $effectiveSchemaVersion;
		
		$isPublications = !empty($requestParams['publications']);
		
		if ($this->_id || $this->_key) {
			if ($this->_version) {
				// TODO: Check memcache and return if present
			}
			
			if (!$this->loaded['primaryData']) {
				$this->loadPrimaryData();
			}
			if (!$this->loaded['itemData']) {
				$this->loadItemData();
			}
		}
		
		if (!isset($requestParams['v'])) {
			$requestParams['v'] = 3;
		}
		
		$regularItem = $this->isRegularItem();
		$embeddedImage = $this->isEmbeddedImageAttachment();
		
		$arr = array();
		if ($requestParams['v'] >= 2) {
			if ($requestParams['v'] >= 3) {
				$arr['key'] = $this->key;
				$arr['version'] = $this->version;
			}
			else {
				$arr['itemKey'] = $this->key;
				$arr['itemVersion'] = $this->version;
			}
			
			$key = $this->getSourceKey();
			if ($key) {
				$arr['parentItem'] = $key;
			}
		}
		$arr['itemType'] = Zotero_ItemTypes::getName($this->itemTypeID);
		
		if ($this->isAttachment()) {
			$arr['linkMode'] = $this->attachmentLinkMode;
		}
		
		// For regular items, show title and creators first
		if ($regularItem) {
			// Get 'title' or the equivalent base-mapped field
			$titleFieldID = Zotero_ItemFields::getFieldIDFromTypeAndBase($this->itemTypeID, 'title');
			$titleFieldName = Zotero_ItemFields::getName($titleFieldID);
			$value = $this->itemData[$titleFieldID];
			$isEmpty = ($value !== false && $value !== null && $value !== "");
			if ($includeEmpty || !$isEmpty) {
				$arr[$titleFieldName] = $isEmpty ? $value : "";
			}
			
			// Creators
			$arr['creators'] = array();
			$creators = $this->getCreators();
			foreach ($creators as $creator) {
				$c = array();
				$c['creatorType'] = Zotero_CreatorTypes::getName($creator['creatorTypeID']);
				
				// Single-field mode
				if ($creator['ref']->fieldMode == 1) {
					$c['name'] = $creator['ref']->lastName;
				}
				// Two-field mode
				else {
					$c['firstName'] = $creator['ref']->firstName;
					$c['lastName'] = $creator['ref']->lastName;
				}
				$arr['creators'][] = $c;
			}
			if (!$arr['creators'] && !$includeEmpty) {
				unset($arr['creators']);
			}
		}
		else {
			$titleFieldID = false;
		}
		
		// Item metadata
		$fields = array_keys($this->itemData);
		foreach ($fields as $field) {
			if ($field == $titleFieldID) {
				continue;
			}
			
			if ($unformattedFields) {
				$value = $this->itemData[$field];
			}
			else {
				$value = $this->getField($field);
			}
			
			$valueIsEmpty = $value === false || $value === null || $value === "";
			if ($valueIsEmpty) {
				if (!$includeEmpty) {
					continue;
				}
				// If request is for an older schema version, don't include empty fields if not in
				// that version. Otherwise, all write requests and requests for items that don't
				// even use new fields would trigger unknown-field errors.
				if (!$isCurrentSchemaVersion) {
					$valid = Zotero_ItemFields::isValidForType(
						$field, $this->itemTypeID, $effectiveSchemaVersion
					);
					if (!$valid) {
						continue;
					}
				}
			}
			
			$fieldName = Zotero_ItemFields::getName($field);
			// TEMP
			if ($fieldName == 'versionNumber') {
				if ($requestParams['v'] < 3) {
					$fieldName = 'version';
				}
			}
			else if ($fieldName == 'accessDate') {
				if ($requestParams['v'] >= 3 && $value !== false && $value !== null && $value !== "") {
					$value = Zotero_Date::sqlToISO8601($value);
				}
			}
			$arr[$fieldName] = ($value !== false && $value !== null && $value !== "") ? $value : "";
		}
		
		if ($embeddedImage) {
			unset($arr['title'], $arr['url'], $arr['accessDate']);
		}
		
		// Embedded note for notes and attachments
		if ($this->isNote() || ($this->isAttachment() && !$embeddedImage)) {
			// Use sanitized version
			$arr['note'] = $this->getNote(true);
		}
		
		if ($this->isAttachment()) {
			$arr['linkMode'] = $this->attachmentLinkMode;
			
			$val = $this->attachmentMIMEType;
			if ($includeEmpty || ($val !== false && $val !== null && $val !== "")) {
				$arr['contentType'] = $val;
			}
			
			if (!$embeddedImage) {
				$val = $this->attachmentCharset;
				if ($includeEmpty || $val) {
					if ($val) {
						// TODO: Move to CharacterSets::getName() after classic sync removal
						$val = Zotero_CharacterSets::toCanonical($val);
					}
					$arr['charset'] = $val;
				}
			}
			
			if ($this->isStoredFileAttachment()) {
				$arr['filename'] = $this->attachmentFilename;
				
				$val = $this->attachmentStorageHash;
				if ($includeEmpty || $val) {
					$arr['md5'] = $val;
				}
				
				$val = $this->attachmentStorageModTime;
				if ($includeEmpty || $val) {
					$arr['mtime'] = $val;
				}
			}
			else if ($arr['linkMode'] == 'linked_file') {
				$val = $this->attachmentPath;
				if ($includeEmpty || $val) {
					$arr['path'] = Zotero_Attachments::decodeRelativeDescriptorString($val);
				}
			}

			// Include lastRead for all user-library attachments here so the cached
			// response entry is client-neutral; the schema-version/client gate is applied
			// at serve time in toResponseJSON() via lastReadVisibleToClient(), since the
			// response-JSON cache key uses effectiveSchemaVersion, not the raw client value.
			$val = $this->attachmentLastRead;
			if ($val && Zotero_Libraries::getType($this->libraryID) == 'user') {
				$arr['lastRead'] = $val;
			}
		}
		
		if ($this->isAnnotation()) {
			if ($this->needsInvalidProp($schemaVersion)) {
				$arr['invalidProp'] = 1;
			}

			$props = ['type', 'authorName', 'text', 'comment', 'color', 'pageLabel', 'sortIndex', 'position'];
			foreach ($props as $prop) {
				if ($prop == 'authorName' && $this->annotationAuthorName === '') {
					continue;
				}
				if ($prop == 'text' && !in_array($this->annotationType, ['highlight', 'underline'])) {
					continue;
				}
				$fullProp = 'annotation' . ucwords($prop);
				$arr[$fullProp] = $this->$fullProp;
			}
		}
		
		// Non-field properties, which don't get shown for publications endpoints
		if (!$isPublications) {
			if ($this->getDeleted()) {
				// TODO: Use true/false in APIv4
				$arr['deleted'] = 1;
			}
			
			if ($this->getPublications()) {
				$arr['inPublications'] = true;
			}
			
			if (!$embeddedImage) {
				// Tags
				$arr['tags'] = array();
				$tags = $this->getTags();
				if ($tags) {
					foreach ($tags as $tag) {
						// Skip empty tags that are still in the database
						if (trim($tag->name) === "") {
							continue;
						}
						$t = array(
							'tag' => $tag->name
						);
						if ($tag->type != 0) {
							$t['type'] = $tag->type;
						}
						$arr['tags'][] = $t;
					}
				}
				
				if ($requestParams['v'] >= 2) {
					// Collections
					if ($this->isTopLevelItem()) {
						$collections = $this->getCollections(true);
						$arr['collections'] = $collections;
					}
					
					// Relations
					$arr['relations'] = $this->getRelations();
				}
			}
			
			if ($requestParams['v'] >= 3) {
				$arr['dateAdded'] = Zotero_Date::sqlToISO8601($this->dateAdded);
				$arr['dateModified'] = Zotero_Date::sqlToISO8601($this->dateModified);
			}
		}
		
		if ($asArray) {
			return $arr;
		}
		
		// Before v3, additional characters were escaped in the JSON, for unclear reasons
		$escapeAll = $requestParams['v'] <= 2;
		
		return Zotero_Utilities::formatJSON($arr, $escapeAll);
	}
	
	
	public function toCSLItem() {
		return Zotero_Cite::retrieveItem($this);
	}
	
	
	//
	//
	// Private methods
	//
	//
	protected function loadItemData($reload = false) {
		if ($this->loaded['itemData'] && !$reload) return;
		
		Z_Core::debug("Loading item data for item $this->id");
		
		// TODO: remove?
		if (!$this->id) {
			trigger_error('Item ID not set before attempting to load data', E_USER_ERROR);
		}
		
		if (!is_numeric($this->id)) {
			trigger_error("Invalid itemID '$this->id'", E_USER_ERROR);
		}
		
		$sql = "SELECT fieldID, value FROM itemData WHERE itemID=?";
		$stmt = Zotero_DB::getStatement($sql, true, Zotero_Shards::getByLibraryID($this->libraryID));
		$this->populateItemData(Zotero_DB::queryFromStatement($stmt, $this->id));
	}
	
	
	/**
	 * Set field values from itemData rows and mark the item data as loaded
	 *
	 * Fields that are valid for the item type but don't have a row are set to false.
	 *
	 * @param array $rows - Rows with 'fieldID' and 'value'
	 */
	private function populateItemData($rows) {
		$this->dataSources['itemData'] = 'db';
		
		$itemTypeFields = Zotero_ItemFields::getItemTypeFields($this->itemTypeID);

		// Initialize fields in schema order so that field ordering in toJSON() is consistent
		// regardless of whether data was loaded from DB (fieldID order) or set during a write
		// (schema order from setType())
		if ($itemTypeFields) {
			foreach ($itemTypeFields as $fieldID) {
				$this->itemData[$fieldID] = null;
			}
		}

		if ($rows) {
			foreach ($rows as $row) {
				$this->setField($row['fieldID'], $row['value'], true, true);
			}
		}
		
		// Mark nonexistent fields as loaded
		if ($itemTypeFields) {
			foreach($itemTypeFields as $fieldID) {
				if (is_null($this->itemData[$fieldID])) {
					$this->itemData[$fieldID] = false;
				}
			}
		}
		
		$this->loaded['itemData'] = true;
	}
	
	
	protected function loadNote($reload = false) {
		if ($this->loaded['note'] && !$reload) return;
		
		$this->noteTitle = null;
		$this->noteText = null;
		
		// Loaded in getNote()
	}
	
	
	private function getNoteHash() {
		if (!$this->isNote() && !$this->isAttachment()) {
			trigger_error("getNoteHash() can only be called on notes and attachments", E_USER_ERROR);
		}
		
		if (!$this->id) {
			return '';
		}
		
		// Store access time for later garbage collection
		//$this->noteAccessTime = new Date();
		
		return Zotero_Notes::getHash($this->libraryID, $this->id);
	}
	
	
	protected function loadCreators($reload = false) {
		if ($this->loaded['creators'] && !$reload) return;
		
		if (!$this->id) {
			trigger_error('Item ID not set for item before attempting to load creators', E_USER_ERROR);
		}
		
		if (!is_numeric($this->id)) {
			trigger_error("Invalid itemID '$this->id'", E_USER_ERROR);
		}
		
		$sql = "SELECT creatorID, creatorTypeID, orderIndex FROM itemCreators
				WHERE itemID=? ORDER BY orderIndex";
		$stmt = Zotero_DB::getStatement($sql, true, Zotero_Shards::getByLibraryID($this->libraryID));
		$this->populateCreators(Zotero_DB::queryFromStatement($stmt, $this->id) ?: []);
	}
	
	
	/**
	 * Set creators from itemCreators rows and mark them as loaded
	 *
	 * @param array $creators - Rows with 'creatorID', 'creatorTypeID', and 'orderIndex'
	 */
	private function populateCreators(array $creators) {
		$this->creators = [];
		$this->loaded['creators'] = true;
		$this->clearChanged('creators');
		
		if (sizeOf($creators) > 1) {
			Zotero_Creators::preloadPrimaryData($this->libraryID, array_column($creators, 'creatorID'));
		}
		
		foreach ($creators as $creator) {
			$creatorObj = Zotero_Creators::get($this->libraryID, $creator['creatorID'], true);
			if (!$creatorObj) {
				throw new Exception("Creator {$creator['creatorID']} not found");
			}
			$this->creators[$creator['orderIndex']] = array(
				'creatorTypeID' => $creator['creatorTypeID'],
				'ref' => $creatorObj
			);
		}
	}
	
	
	protected function loadCollections($reload = false) {
		if ($this->loaded['collections'] && !$reload) return;
		
		if (!$this->id) {
			return;
		}
		
		Z_Core::debug("Loading collections for item $this->id");
		
		$sql = "SELECT C.key FROM collectionItems "
			. "JOIN collections C USING (collectionID) "
			. "WHERE itemID=?";
		$this->collections = Zotero_DB::columnQuery(
			$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
		);
		if (!$this->collections) {
			$this->collections = [];
		}
		sort($this->collections);
		$this->loaded['collections'] = true;
		$this->clearChanged('collections');
	}
	
	
	protected function loadTags($reload = false) {
		if ($this->loaded['tags'] && !$reload) return;
		
		if (!$this->id) {
			return;
		}
		
		Z_Core::debug("Loading tags for item $this->id");
		
		$sql = "SELECT tagID FROM itemTags JOIN tags USING (tagID) WHERE itemID=?";
		$tagIDs = Zotero_DB::columnQuery(
			$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
		);
		$this->tags = [];
		if ($tagIDs) {
			foreach ($tagIDs as $tagID) {
				$this->tags[] = Zotero_Tags::get($this->libraryID, $tagID, true);
			}
		}
		$this->loaded['tags'] = true;
		$this->clearChanged('tags');
	}
	
	
	/**
	 * @return {array<string>}  An array of related item keys
	 */
	private function getRelatedItems() {
		$predicate = Zotero_Relations::$relatedItemPredicate;
		
		$relations = $this->getRelations();
		if (empty($relations->$predicate)) {
			return [];
		}
		
		$relatedItemURIs = is_string($relations->$predicate)
			? [$relations->$predicate]
			: $relations->$predicate;
		
		// Pull out object values from related-item relations, turn into items, and pull out keys
		$keys = [];
		foreach ($relatedItemURIs as $relatedItemURI) {
			$item = Zotero_URI::getURIItem($relatedItemURI);
			if ($item) {
				$keys[] = $item->key;
			}
		}
		return array_unique($keys);
	}
	
	
	/**
	 * @param {array<string>} $itemKeys
	 * @return {Boolean}  TRUE if related items were changed, FALSE if not
	 */
	private function setRelatedItems($itemKeys) {
		if (!is_array($itemKeys))  {
			throw new Exception('$itemKeys must be an array');
		}
		
		$predicate = Zotero_Relations::$relatedItemPredicate;
		
		$relations = $this->getRelations();
		if (!isset($relations->$predicate)) {
			$relations->$predicate = [];
		}
		else if (is_string($relations->$predicate)) {
			$relations->$predicate = [$relations->$predicate];
		}
		
		$currentKeys = array_map(function ($objectURI) {
			$key = substr($objectURI, -8);
			return Zotero_ID::isValidKey($key) ? $key : false;
		}, $relations->$predicate);
		$currentKeys = array_filter($currentKeys);
		
		$oldKeys = []; // items being kept
		$newKeys = []; // new items
		
		if (!$itemKeys) {
			if (!$currentKeys) {
				Z_Core::debug("No related items added", 4);
				return false;
			}
		}
		else {
			foreach ($itemKeys as $itemKey) {
				if ($itemKey == $this->key) {
					Z_Core::debug("Can't relate item to itself in Zotero.Item.setRelatedItems()", 2);
					continue;
				}
				
				if (in_array($itemKey, $currentKeys)) {
					Z_Core::debug("Item {$this->key} is already related to item $itemKey");
					$oldKeys[] = $itemKey;
					continue;
				}
				
				// TODO: check if related on other side (like client)?
				
				$newKeys[] = $itemKey;
			}
		}
		
		// If new or changed keys, update relations with new related items
		if ($newKeys || sizeOf($oldKeys) != sizeOf($currentKeys)) {
			$prefix = Zotero_URI::getLibraryURI($this->libraryID) . "/items/";
			$relations->$predicate = array_map(function ($key) use ($prefix) {
				return $prefix . $key;
			}, array_merge($oldKeys, $newKeys));
			$this->setRelations($relations);
			return true;
		}
		else {
			Z_Core::debug('Related items not changed', 4);
			return false;
		}
	}
	
	
	protected function loadRelations($reload = false) {
		if ($this->loaded['relations'] && !$reload) return;
		
		if (!$this->id) {
			return;
		}
		
		Z_Core::debug("Loading relations for item $this->id");
		
		$this->loadPrimaryData(false, true);
		
		$itemURI = Zotero_URI::getItemURI($this);
		
		$bySubject = Zotero_Relations::getByURIs($this->libraryID, $itemURI);
		$relatedByObject = Zotero_Relations::getByURIs(
			$this->libraryID, false, Zotero_Relations::$relatedItemPredicate, $itemURI
		);
		$linkedByObject = Zotero_Relations::getByURIs(
			$this->libraryID, false, Zotero_Relations::$linkedObjectPredicate, $itemURI
		);
		
		// TEMP: Get old-style related items
		$sql = "SELECT `key` FROM itemRelated IR "
			. "JOIN items I ON (IR.linkedItemID=I.itemID) "
			. "WHERE IR.itemID=?";
		$relatedItemKeys = Zotero_DB::columnQuery($sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID));
		// Reverse as well
		$sql = "SELECT `key` FROM itemRelated IR JOIN items I USING (itemID) WHERE IR.linkedItemID=?";
		$reverseRelatedItemKeys = Zotero_DB::columnQuery(
			$sql, $this->id, Zotero_Shards::getByLibraryID($this->libraryID)
		);
		
		$this->populateRelations(
			$bySubject,
			$relatedByObject,
			$linkedByObject,
			array_merge($relatedItemKeys ?: [], $reverseRelatedItemKeys ?: [])
		);
	}
	
	
	/**
	 * Combine relations from all sources, in either direction, and mark the relations as loaded
	 *
	 * @param Zotero_Relation[] $bySubject - Relations with this item as the subject
	 * @param Zotero_Relation[] $relatedByObject - dc:relation relations with this item as the object
	 * @param Zotero_Relation[] $linkedByObject - owl:sameAs relations with this item as the object
	 * @param string[] $relatedItemKeys - Keys of old-style related items, in either direction
	 */
	private function populateRelations($bySubject, $relatedByObject, $linkedByObject, $relatedItemKeys) {
		$relations = [];
		$seen = [];
		foreach ($bySubject as $rel) {
			$relations[] = [$rel->predicate, $rel->object];
			$seen[$rel->predicate][$rel->object] = true;
		}
		
		// Related items are bidirectional, so include any with this item as the object
		foreach ($relatedByObject as $rel) {
			// Only add if not already added in other direction
			if (!isset($seen[$rel->predicate][$rel->subject])) {
				$relations[] = [$rel->predicate, $rel->subject];
				$seen[$rel->predicate][$rel->subject] = true;
			}
		}
		
		// Also include any owl:sameAs relations with this item as the object
		// (as sent by client via classic sync)
		foreach ($linkedByObject as $rel) {
			$relations[] = [$rel->predicate, $rel->subject];
		}
		
		// TEMP: Old-style related items
		if ($relatedItemKeys) {
			$prefix = Zotero_URI::getLibraryURI($this->libraryID) . "/items/";
			$predicate = Zotero_Relations::$relatedItemPredicate;
			foreach ($relatedItemKeys as $key) {
				$relations[] = [$predicate, $prefix . $key];
			}
		}
		
		$this->relations = $relations;
		$this->loaded['relations'] = true;
		$this->clearChanged('relations');
	}
	
	
	/**
	 * Fill in data loaded in bulk by Zotero_Items::preloadResponseData() and
	 * Zotero_Items::preloadUncachedResponseData()
	 *
	 * Data that's already loaded is left alone.
	 *
	 * @param string $type
	 * @param mixed $data
	 */
	public function setPreloadedData($type, $data) {
		switch ($type) {
			case 'itemAttachments':
			case 'groupItems':
				if (!isset($this->dbRows[$type])) {
					$this->dbRows[$type] = $data;
				}
				break;
			
			case 'source':
				if (!isset($this->sourceItem)) {
					// getSource() treats non-integers as keys
					$this->sourceItem = $data ? (int) $data : false;
				}
				break;
			
			case 'bestAttachment':
			case 'storageFile':
			case 'tagIDs':
				$this->$type = $data;
				break;
			
			case 'creators':
				if (!$this->loaded['creators']) {
					$this->populateCreators($data);
				}
				break;
			
			case 'deleted':
				$this->_deleted ??= $data;
				break;
			
			case 'inPublications':
				$this->inPublications ??= $data;
				break;
			
			case 'numNotes':
			case 'numAttachments':
			case 'numAnnotations':
				if (!isset($this->$type)) {
					$this->$type = (int) $data;
				}
				break;
			
			case 'itemData':
				if (!$this->loaded['itemData']) {
					$this->populateItemData($data);
				}
				break;
			
			case 'collections':
				if (!$this->loaded['collections']) {
					sort($data);
					$this->collections = $data;
					$this->loaded['collections'] = true;
					$this->clearChanged('collections');
				}
				break;
			
			case 'relations':
				if (!$this->loaded['relations']) {
					$this->populateRelations(
						$data['bySubject'],
						$data['relatedByObject'],
						$data['linkedByObject'],
						$data['relatedItemKeys']
					);
				}
				break;
			
			default:
				throw new Exception("Invalid preload type '$type'");
		}
	}
	
	
	private function getETag() {
		if (!$this->loaded['primaryData']) {
			$this->loadPrimaryData();
		}
		return md5($this->serverDateModified . $this->version);
	}
	
	
	/**
	 * Throw if item is a top-level attachment and isn't either a file attachment (imported or linked)
	 * or an imported web PDF
	 *
	 * NOTE: This is currently unused, because 1) these items still exist in people's databases from
	 * early Zotero versions (and could be modified and uploaded at any time) and 2) it's apparently
	 * still possible to create them on Linux/Windows by dragging child items out, which is a bug.
	 * In any case, if this were to be enforced, the client would need to properly prevent that on all
	 * platforms, convert those items in a schema update step by adding parent items (which would
	 * probably make people unhappy (though so would things breaking because we forgot they existed in
	 * old databases)), and old clients would need to be cut off from syncing.
	 */
	private function checkTopLevelAttachment() {
		if (!$this->isAttachment()) {
			return;
		}
		if ($this->getSourceKey()) {
			return;
		}
		$linkMode = $this->attachmentLinkMode;
		if ($linkMode == 'linked_url'
				|| ($linkMode == 'imported_url' && $this->attachmentContentType != 'application/pdf')) {
			throw new Exception("Only file attachments and PDFs can be top-level items", Z_ERROR_INVALID_INPUT);
		}
	}
}
?>
