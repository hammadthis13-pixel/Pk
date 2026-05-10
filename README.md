# PK 68 - Teen Patti (3 Patti) Game

A complete Teen Patti casino card game with player interface and admin panel.

## Files

| File | Description |
|------|-------------|
| `index.php` | Player-facing game — login, register, play Teen Patti, bet, view history |
| `admin.php` | Admin panel — manage users, view stats, game history, settings |

## Features

### Player Game (index.php)
- Login / Register system
- 10,000 free chips on signup
- Teen Patti card game vs dealer
- Full hand ranking: Trail > Pure Sequence > Sequence > Color > Pair > High Card
- Betting with quick-bet buttons and ALL IN
- Payout multipliers (3x for Trail/Pure Sequence, 2.5x for Sequence, 1.95x for others)
- Game history with last 10 games
- Responsive mobile-friendly design

### Admin Panel (admin.php)
- Dashboard with total users, games, bets, payouts, house profit
- Top players leaderboard
- User management: add/set balance, reset stats, delete users
- Complete game history log
- Game settings: site name, min/max bet
- Change admin password
- Clear all history (danger zone)

## Setup

1. Place both files in any PHP-enabled web server directory
2. Open `index.php` in browser to play
3. Open `admin.php` to manage (default password: `admin123`)

The game uses SQLite — no database setup needed. The `teen_patti.db` file is created automatically.

## Requirements
- PHP 7.4+ with SQLite3 extension
