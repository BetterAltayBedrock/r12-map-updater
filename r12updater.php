<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use pocketmine\network\mcpe\NetworkBinaryStream;
use pocketmine\nbt\BigEndianNBTStream;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;

// --- FILE PATHS ---
$nbtOldPath = __DIR__ . '/input/old/canonical_block_states.nbt';
$r12Path    = __DIR__ . '/input/old/r12_to_current_block_map.json';
$nbtNewPath = __DIR__ . '/input/new/canonical_block_states.nbt';
$outputPath = __DIR__ . '/output/r12_to_current_block_map.json';

// Use block_palette.nbt if there is no canonical_block_states.nbt
if (!file_exists($nbtOldPath) && file_exists(__DIR__ . '/input/old/block_palette.nbt')) {
	$nbtOldPath = __DIR__ . '/input/old/block_palette.nbt';
}
if (!file_exists($nbtNewPath) && file_exists(__DIR__ . '/input/new/block_palette.nbt')) {
	$nbtNewPath = __DIR__ . '/input/new/block_palette.nbt';
}

if (!file_exists($nbtOldPath) || !file_exists($r12Path) || !file_exists($nbtNewPath)) {
	die("ERROR: Please ensure the old canonical_block_states.nbt / block_palette.nbt, old R12 JSON, and new NBT files are present!\n");
}

echo "1. Parsing old and new canonical_block_states.nbt/block_palette.nbt files...\n";
$oldCanonical = parseNbtStates($nbtOldPath);
$newCanonical = parseNbtStates($nbtNewPath);

// Group new states by block name for precise matching
$newStatesByName = [];
foreach ($newCanonical as $state) {
	if (isset($state['name'])) {
		$newStatesByName[$state['name']][] = $state;
	}
}

// Build a hash map for fast exact-matching
$newHashMap = [];
foreach ($newCanonical as $state) {
	$newHashMap[stateToHash($state)] = $state;
}

echo "2. Loading old R12 map...\n";
$r12Data = json_decode(file_get_contents($r12Path), true);
$updatedCount = 0;

echo "3. Transferring modified states accurately to the R12 map...\n";

foreach ($r12Data as &$entry) {
	if (!isset($entry['blockState'])) {
		continue;
	}

	$oldState = $entry['blockState'];
	$oldHash  = stateToHash($oldState);

	// Only update if this exact state combination no longer exists in the new NBT
	if (!isset($newHashMap[$oldHash])) {
		$targetName = $oldState['name'] ?? '';

		if (isset($newStatesByName[$targetName])) {
			$candidates = $newStatesByName[$targetName];

			// Find the candidate that best matches the old properties (e.g., weirdo_direction)
			$bestMatch = findBestMatchForState($oldState, $candidates);

			if ($bestMatch !== null) {
				$newStates = $bestMatch['states'] ?? [];

				// Preserve exact key order of the original entry
				$orderedBlockState = [];
				foreach ($oldState as $k => $v) {
					if ($k === 'states') {
						$orderedBlockState['states'] = $newStates;
					} elseif ($k === 'version' && isset($bestMatch['version'])) {
						$orderedBlockState['version'] = $bestMatch['version'];
					} else {
						$orderedBlockState[$k] = $v;
					}
				}

				if (!isset($orderedBlockState['states']) && !empty($newStates)) {
					$orderedBlockState['states'] = $newStates;
				}

				$entry['blockState'] = $orderedBlockState;
				$updatedCount++;
			}
		}
	}
}
unset($entry);

echo "4. Saving updated R12 map file...\n";

$jsonString = json_encode($r12Data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$jsonString = str_replace("\r\n", "\n", $jsonString);

if (!is_dir(dirname($outputPath))) {
	mkdir(dirname($outputPath), 0777, true);
}

file_put_contents($outputPath, $jsonString);

echo "SUCCESS! Modified block states in R12: $updatedCount\n";


// --- HELPER FUNCTIONS ---

/**
 * Parses an NBT file (supports both canonical_block_states.nbt and block_palette.nbt)
 * and converts all compound tags into associative PHP arrays.
 */
function parseNbtStates(string $path) : array {
	$content = file_get_contents($path);
	$states = [];

	// Check if it's a block_palette.nbt (gzip compressed BigEndian NBT)
	$decompressed = @gzdecode($content);
	if ($decompressed !== false) {
		try {
			$bigEndianStream = new BigEndianNBTStream();
			$root = $bigEndianStream->read($decompressed);
			if ($root instanceof CompoundTag) {
				$rootValues = $root->getValue();
				if (isset($rootValues['blocks']) && $rootValues['blocks'] instanceof ListTag) {
					foreach ($rootValues['blocks']->getValue() as $blockCompound) {
						if ($blockCompound instanceof CompoundTag) {
							$states[] = compoundToArray($blockCompound);
						}
					}
					if (!empty($states)) {
						return $states;
					}
				}
			}
		} catch (\Throwable $e) {
			// Fallback to standard network stream if parsing as palette fails
		}
	}

	// Default fallback for canonical_block_states.nbt
	$stream = new NetworkBinaryStream($content);
	while (!$stream->feof()) {
		try {
			$tag = $stream->getNbtCompoundRoot();
			if ($tag instanceof CompoundTag) {
				$states[] = compoundToArray($tag);
			}
		} catch (\Throwable $e) {
			break;
		}
	}
	return $states;
}

/**
 * Recursively converts PocketMine NBT tags to native PHP arrays.
 */
function compoundToArray(CompoundTag $tag) : array {
	$result = [];
	foreach ($tag->getValue() as $name => $innerTag) {
		if ($innerTag instanceof CompoundTag) {
			$result[$name] = compoundToArray($innerTag);
		} elseif ($innerTag instanceof ListTag) {
			$list = [];
			foreach ($innerTag->getValue() as $elem) {
				$list[] = $elem instanceof CompoundTag ? compoundToArray($elem) : $elem->getValue();
			}
			$result[$name] = $list;
		} else {
			$result[$name] = $innerTag->getValue();
		}
	}
	return $result;
}

/**
 * Recursively sorts array keys to ensure consistent JSON hashes.
 */
function normalizeState(mixed $data) : mixed {
	if (is_array($data)) {
		ksort($data);
		foreach ($data as $key => $value) {
			$data[$key] = normalizeState($value);
		}
	}
	return $data;
}

/**
 * Generates a unique string hash for a block state.
 */
function stateToHash(array $state) : string {
	return json_encode(normalizeState($state), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * Compares old properties (e.g., weirdo_direction = 2) against all candidates
 * and returns the candidate with the highest matching score.
 */
function findBestMatchForState(array $oldState, array $candidates) : ?array{
	$oldProps = $oldState['states'] ?? [];

	if(count($candidates) === 1){
		return $candidates[0];
	}

	$bestCandidate = null;
	$maxScore = -1;

	foreach($candidates as $candidate){
		$candidateProps = $candidate['states'] ?? [];
		$score = 0;

		foreach($oldProps as $key => $value){
			if(array_key_exists($key, $candidateProps) && $candidateProps[$key] === $value){
				$score++;
			}
		}

		if($score > $maxScore){
			$maxScore = $score;
			$bestCandidate = $candidate;
		}
	}

	return $bestCandidate;
}