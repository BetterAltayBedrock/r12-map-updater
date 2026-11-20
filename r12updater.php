<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use pocketmine\nbt\BigEndianNBTStream;
use pocketmine\network\mcpe\NetworkBinaryStream;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;

$options  = parseArguments(array_slice($_SERVER['argv'] ?? [], 1));
$inputDir = __DIR__ . '/input';

$r12Path    = $options['map'] ?? $inputDir . '/old/r12_to_current_block_map.json';
$outputPath = $options['output'] ?? __DIR__ . '/output/r12_to_current_block_map.json';
$nbtNewPath = $options['palette'] ?? findNbtFile($inputDir . '/new');

if (!is_file($r12Path)) {
    die("ERROR: R12 map not found at $r12Path (use --map=<file> to point at another file)!\n");
}
if ($nbtNewPath === null || !is_file($nbtNewPath)) {
    die("ERROR: No block palette found (put canonical_block_states.nbt / block_palette.nbt into input/new or use --palette=<file>)!\n");
}

echo "1. Parsing canonical_block_states.nbt/block_palette.nbt...\n";

$newStatesByName = [];
$knownNewStates  = [];
foreach (parseNbtStates($nbtNewPath) as $state) {
    $knownNewStates[stateToHash($state)] = true;

    if (isset($state['name'])) {
        $newStatesByName[$state['name']][] = $state;
    }
}

echo "2. Loading old R12 map...\n";
$r12Json = file_get_contents($r12Path);
if ($r12Json === false) {
    die("ERROR: Could not read $r12Path\n");
}

try {
    $r12Data = json_decode($r12Json, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    die("ERROR: Could not parse $r12Path: " . $e->getMessage() . "\n");
}
unset($r12Json);

if (!is_array($r12Data)) {
    die("ERROR: $r12Path does not contain a JSON array!\n");
}

$updatedCount = 0;

echo "3. Transferring modified states accurately to the R12 map...\n";

foreach ($r12Data as &$entry) {
    if (!isset($entry['blockState'])) {
        continue;
    }

    $oldState = $entry['blockState'];

    if (isset($knownNewStates[stateToHash($oldState)])) {
        continue;
    }

    $candidates = $newStatesByName[$oldState['name'] ?? ''] ?? null;
    if ($candidates === null) {
        continue;
    }

    $bestMatch = findBestMatchForState($oldState, $candidates);
    if ($bestMatch === null) {
        continue;
    }

    $newStates = $bestMatch['states'] ?? [];

    // Keep the original key order so the diff stays readable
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

    if (!isset($orderedBlockState['states']) && $newStates !== []) {
        $orderedBlockState['states'] = $newStates;
    }

    $entry['blockState'] = $orderedBlockState;
    $updatedCount++;
}
unset($entry);

echo "4. Saving updated R12 map file...\n";

$jsonString = json_encode($r12Data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$jsonString = str_replace("\r\n", "\n", $jsonString);

$outputDir = dirname($outputPath);
if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true) && !is_dir($outputDir)) {
    die("ERROR: Could not create output directory $outputDir\n");
}

if (file_put_contents($outputPath, $jsonString) === false) {
    die("ERROR: Could not write $outputPath\n");
}

echo "SUCCESS! Modified block states in R12: $updatedCount\n";

function parseArguments(array $args) : array {
    $options = [];
    foreach ($args as $arg) {
        if (!str_starts_with($arg, '--') || !str_contains($arg, '=')) {
            die("ERROR: Unknown argument '$arg'.\n" . usageText());
        }

        [$name, $value] = explode('=', substr($arg, 2), 2);
        if (!in_array($name, ['map', 'palette', 'output'], true)) {
            die("ERROR: Unknown option '--$name'.\n" . usageText());
        }

        $options[$name] = $value;
    }

    return $options;
}

function usageText() : string {
    return "Usage: php r12updater.php [--map=<file>] [--palette=<file>] [--output=<file>]\n"
        . "  --map      R12 map to update (default: input/old/r12_to_current_block_map.json)\n"
        . "  --palette  New canonical_block_states.nbt / block_palette.nbt (default: input/new/...)\n"
        . "  --output   Where to write the updated map (default: output/r12_to_current_block_map.json)\n";
}

function findNbtFile(string $directory) : ?string {
    foreach (['canonical_block_states.nbt', 'block_palette.nbt'] as $fileName) {
        $path = $directory . '/' . $fileName;
        if (is_file($path)) {
            return $path;
        }
    }

    return null;
}

function parseNbtStates(string $path) : array {
    $content = file_get_contents($path);
    if ($content === false) {
        die("ERROR: Could not read NBT file $path\n");
    }

    if (str_starts_with($content, "\x1f\x8b")) {
        $decompressed = gzdecode($content);
        if ($decompressed !== false) {
            try {
                $root = (new BigEndianNBTStream())->read($decompressed);
            } catch (\Throwable $e) {
                $root = null;
            }

            if ($root instanceof CompoundTag) {
                $blocks = $root->getValue()['blocks'] ?? null;
                if ($blocks instanceof ListTag) {
                    $states = [];
                    foreach ($blocks->getValue() as $blockCompound) {
                        if ($blockCompound instanceof CompoundTag) {
                            $states[] = compoundToArray($blockCompound);
                        }
                    }
                    if ($states !== []) {
                        return $states;
                    }
                }
            }
        }
    }

    $stream = new NetworkBinaryStream($content);
    $states = [];
    while (!$stream->feof()) {
        try {
            $tag = $stream->getNbtCompoundRoot();
        } catch (\Throwable $e) {
            break;
        }

        $states[] = compoundToArray($tag);
    }

    return $states;
}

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

function normalizeState(mixed $data) : mixed {
    if (is_array($data)) {
        ksort($data);
        foreach ($data as $key => $value) {
            $data[$key] = normalizeState($value);
        }
    }

    return $data;
}

function stateToHash(array $state) : string {
    return json_encode(normalizeState($state), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function findBestMatchForState(array $oldState, array $candidates) : ?array{
    $oldProps = $oldState['states'] ?? [];

    if(count($candidates) === 1){
        return $candidates[0];
    }

    $propCount = count($oldProps);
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

            // Ties keep the first candidate, so a perfect score can stop the search
            if($maxScore === $propCount){
                break;
            }
        }
    }

    return $bestCandidate;
}