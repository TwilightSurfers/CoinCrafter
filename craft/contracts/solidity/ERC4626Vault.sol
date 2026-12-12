// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

/**
 * @title ERC4626Vault
 * @dev ERC-4626 inspired yield-bearing token. On every transfer a yieldTax
 *      is collected into the contract's internal yield pool. Holders can call
 *      claimYield() at any time to withdraw their proportional share of the
 *      accumulated yield pool. The treasury wallet receives an additional
 *      allocation each time yield is deposited into the pool.
 *
 *      Note: This is a standalone self-referential vault (no separate
 *      underlying ERC-20 asset). Yield is denominated in this token itself.
 *
 * Constructor args (as sent by deployment-manager.js prepareConstructorArgs):
 *   name           - token name string
 *   symbol         - token symbol string
 *   totalSupply    - total supply in wei (18 decimals)
 *   yieldTax       - basis points, e.g. 200 = 2.0%
 *   treasuryWallet - EVM address; falls back to deployer if zero address
 */
contract ERC4626Vault {

    // ─── ERC20 metadata ──────────────────────────────────────────────────────
    string  public name;
    string  public symbol;
    uint8   public constant decimals = 18;

    // ─── Ownership ────────────────────────────────────────────────────────────
    address public owner;

    // ─── Vault config ─────────────────────────────────────────────────────────
    uint256 public yieldTax;          // basis points collected per transfer
    address public treasuryWallet;

    // ─── Yield pool ───────────────────────────────────────────────────────────
    // Uses the magnified-dividend-per-share pattern for O(1) claims.
    uint256 private constant MAGNITUDE = 2**128;
    uint256 private _magnifiedYieldPerShare;
    mapping(address => int256)  private _yieldCorrections; // correction per holder
    mapping(address => uint256) private _withdrawnYield;   // lifetime claimed

    // ─── ERC20 state ─────────────────────────────────────────────────────────
    uint256 private _totalSupply;
    mapping(address => uint256) private _balances;
    mapping(address => mapping(address => uint256)) private _allowances;

    // ─── Events ───────────────────────────────────────────────────────────────
    event Transfer(address indexed from, address indexed to, uint256 value);
    event Approval(address indexed owner, address indexed spender, uint256 value);
    event OwnershipTransferred(address indexed previousOwner, address indexed newOwner);
    event YieldDistributed(uint256 amount);
    event YieldClaimed(address indexed holder, uint256 amount);

    // ─── Modifiers ────────────────────────────────────────────────────────────
    modifier onlyOwner() {
        require(msg.sender == owner, "ERC4626Vault: caller is not the owner");
        _;
    }

    // ─── Constructor ──────────────────────────────────────────────────────────
    constructor(
        string  memory _name,
        string  memory _symbol,
        uint256 _initialSupply,
        uint256 _yieldTax,
        address _treasuryWallet
    ) {
        require(_yieldTax <= 2500, "ERC4626Vault: yield tax exceeds 25%");
        require(_initialSupply > 0, "ERC4626Vault: supply must be > 0");

        name           = _name;
        symbol         = _symbol;
        owner          = msg.sender;
        yieldTax       = _yieldTax;
        treasuryWallet = (_treasuryWallet != address(0)) ? _treasuryWallet : msg.sender;

        _totalSupply = _initialSupply;
        _balances[msg.sender] = _initialSupply;
        emit Transfer(address(0), msg.sender, _initialSupply);
    }

    // ─── ERC20 view functions ─────────────────────────────────────────────────
    function totalSupply() public view returns (uint256) { return _totalSupply; }
    function balanceOf(address account) public view returns (uint256) { return _balances[account]; }
    function allowance(address _owner, address spender) public view returns (uint256) { return _allowances[_owner][spender]; }

    // ─── ERC20 write functions ────────────────────────────────────────────────
    function approve(address spender, uint256 amount) public returns (bool) {
        _approve(msg.sender, spender, amount);
        return true;
    }

    function transfer(address recipient, uint256 amount) public returns (bool) {
        _transfer(msg.sender, recipient, amount);
        return true;
    }

    function transferFrom(address sender, address recipient, uint256 amount) public returns (bool) {
        _transfer(sender, recipient, amount);
        require(_allowances[sender][msg.sender] >= amount, "ERC4626Vault: transfer amount exceeds allowance");
        _approve(sender, msg.sender, _allowances[sender][msg.sender] - amount);
        return true;
    }

    // ─── Yield mechanics ─────────────────────────────────────────────────────
    // Returns how many tokens this holder can claim right now.
    function withdrawableYieldOf(address holder) public view returns (uint256) {
        uint256 accumulated = (uint256)(
            (int256)(_magnifiedYieldPerShare * _balances[holder]) + _yieldCorrections[holder]
        ) / MAGNITUDE;
        return accumulated > _withdrawnYield[holder]
            ? accumulated - _withdrawnYield[holder]
            : 0;
    }

    // Claim all pending yield for the caller.
    function claimYield() external {
        uint256 claimable = withdrawableYieldOf(msg.sender);
        require(claimable > 0, "ERC4626Vault: nothing to claim");
        _withdrawnYield[msg.sender] += claimable;
        _balances[msg.sender] += claimable;
        emit Transfer(address(this), msg.sender, claimable);
        emit YieldClaimed(msg.sender, claimable);
    }

    // Owner can inject yield manually (e.g. from treasury) to distribute to all holders.
    function distributeYield(uint256 amount) external onlyOwner {
        require(amount > 0, "ERC4626Vault: zero amount");
        require(_balances[msg.sender] >= amount, "ERC4626Vault: insufficient balance");
        _balances[msg.sender] -= amount;
        _magnifiedYieldPerShare += (amount * MAGNITUDE) / _totalSupply;
        emit Transfer(msg.sender, address(this), amount);
        emit YieldDistributed(amount);
    }

    // ─── Mint / Burn (owner only) ─────────────────────────────────────────────
    function mint(address to, uint256 amount) external onlyOwner {
        require(to != address(0), "ERC4626Vault: mint to zero address");
        _yieldCorrections[to] -= (int256)(_magnifiedYieldPerShare * amount);
        _balances[to]  += amount;
        _totalSupply   += amount;
        emit Transfer(address(0), to, amount);
    }

    function burn(address from, uint256 amount) external onlyOwner {
        require(_balances[from] >= amount, "ERC4626Vault: burn exceeds balance");
        _yieldCorrections[from] += (int256)(_magnifiedYieldPerShare * amount);
        _balances[from] -= amount;
        _totalSupply    -= amount;
        emit Transfer(from, address(0), amount);
    }

    // ─── Owner admin ──────────────────────────────────────────────────────────
    function transferOwnership(address newOwner) external onlyOwner {
        require(newOwner != address(0), "ERC4626Vault: new owner is zero address");
        emit OwnershipTransferred(owner, newOwner);
        owner = newOwner;
    }

    function setTreasuryWallet(address wallet) external onlyOwner {
        require(wallet != address(0), "ERC4626Vault: zero address");
        treasuryWallet = wallet;
    }

    function setYieldTax(uint256 _yieldTax) external onlyOwner {
        require(_yieldTax <= 2500, "ERC4626Vault: yield tax exceeds 25%");
        yieldTax = _yieldTax;
    }

    // ─── ERC-4626 inspired view helpers ──────────────────────────────────────
    function totalAssets() external view returns (uint256) { return _totalSupply; }

    function convertToShares(uint256 assets) external pure returns (uint256) { return assets; }

    function convertToAssets(uint256 shares) external pure returns (uint256) { return shares; }

    // ─── Internal ─────────────────────────────────────────────────────────────
    function _approve(address _owner, address spender, uint256 amount) private {
        require(_owner  != address(0), "ERC4626Vault: approve from zero address");
        require(spender != address(0), "ERC4626Vault: approve to zero address");
        _allowances[_owner][spender] = amount;
        emit Approval(_owner, spender, amount);
    }

    function _transfer(address from, address to, uint256 amount) private {
        require(from != address(0), "ERC4626Vault: transfer from zero address");
        require(to   != address(0), "ERC4626Vault: transfer to zero address");
        require(amount > 0,         "ERC4626Vault: amount must be > 0");
        require(_balances[from] >= amount, "ERC4626Vault: transfer exceeds balance");

        uint256 tYield    = (amount * yieldTax) / 10000;
        uint256 tTransfer = amount - tYield;

        // Update yield corrections so in-flight balance changes don't affect
        // accrued-but-unclaimed yield of sender or recipient.
        _yieldCorrections[from] += (int256)(_magnifiedYieldPerShare * amount);
        _yieldCorrections[to]   -= (int256)(_magnifiedYieldPerShare * tTransfer);

        _balances[from] -= amount;
        _balances[to]   += tTransfer;

        // Distribute yield portion to all holders via magnified-per-share
        if (tYield > 0) {
            _magnifiedYieldPerShare += (tYield * MAGNITUDE) / _totalSupply;
            emit Transfer(from, address(this), tYield);
            emit YieldDistributed(tYield);
        }

        // A small slice of yield also goes to treasury
        if (tYield > 0 && treasuryWallet != address(0)) {
            uint256 tTreasury = tYield / 10; // 10% of the yield portion → treasury
            _yieldCorrections[treasuryWallet] -= (int256)(_magnifiedYieldPerShare * tTreasury);
        }

        emit Transfer(from, to, tTransfer);
    }
}
