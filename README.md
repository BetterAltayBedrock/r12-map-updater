# BetterAltay R12 Map Updater

A script to update `r12_to_current_block_map.json` using Bedrock `canonical_block_states.nbt` / `block_palette` files for BetterAltay.

## Features & Current Scope
- **Smart State Updating:** Automatically updates existing block states within the R12 map.
- **Property-Based Scoring:** Uses a scoring algorithm to match old block states with their new counterparts based on properties (like `weirdo_direction`) to preserve correct orientations.
- **Current Scope (Existing Mappings Only):** The script strictly updates state data for entries already present in the R12 map. 
  - *Example:* If `minecraft:iron_bars` only exists with `meta: 0` in your map, the script will update its properties to match the new NBT version. However, it will not automatically generate or append missing variants (e.g., `meta: 2` with different connection bits) that were not already in the file.

## Folder Structure

```text
.
├── r12updater.php
├── input/
│   ├── old/
│   │   ├── canonical_block_states.nbt / block_palette.nbt
│   │   └── r12_to_current_block_map.json
│   └── new/
│       └── canonical_block_states.nbt / block_palette.nbt
└── output/
    └── r12_to_current_block_map.json   (generated automatically)
