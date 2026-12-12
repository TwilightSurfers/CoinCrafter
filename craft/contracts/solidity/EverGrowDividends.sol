// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

/**
 * @title EverGrowDividends
 * @dev ERC20 token with an on-chain dividend tracker using the magnified-
 *      dividend-per-share (MDS) pattern. On every transfer:
 *        - dividendTax  → accumulated in contract; holders claimDividends()
 *        - buybackTax   → forwarded to taxWallet (for manual buybacks)
 *        - marketingTax → forwarded to marketingWallet
 *
 *      developmentWallet, founderWallet, and reserveWallet receive a one-time
 *      initial allocation from the deployer's supply (5% / 3% / 2%).
 *
 * Constructor args (as sent by deployment-manager.js prepareConstructorArgs):
 *   name               - token name
 *   symbol             - token symbol
 *   totalSupply        - total supply in wei (18 decimals)
 *   dividendTax        - basis points (e.g. 300 = 3.0%)
 *   buybackTax         - basis points (e.g. 200 = 2.0%)
 *   marketingTax       - basis points (e.g. 100 = 1.0%)
 *   marketingWallet    - address (or zero → deployer)
 *   developmentWallet  - address (or zero → deployer)
 *   founderWallet      - address (or zero → deployer)
 *   taxWallet          - address for buyback funds (or zero → deployer)
 *   reserveWallet      - address (or zero → deployer)
 */
contract EverGrowDividends {

    // ─── ERC20 metadata ──────────────────────────────────────────────────────
    string  public name;
    string  public symbol;
    uint8   public constant decimals = 18;

    // ─── Ownership ────────────────────────────────────────────────────────────
    address public owner;

    // ─── Tax config ───────────────────────────────────────────────────────────
    uint256 public dividendTax;
    uint256 public buybackTax;
    uint256 public marketingTax;
    address public marketingWallet;
    address public developmentWallet;
    address public founderWallet;
    address public taxWallet;
    address public reserveWallet;

    // ─── ERC20 state ─────────────────────────────────────────────────────────
    uint256 private _totalSupply;
    mapping(address => uint256) private _balances;
    mapping(address => mapping(address => uint256)) private _allowances;

    // ─── Dividend tracker (MDS pattern) ───────────────────────────────────────
    // magnifiedDividendPerShare increases each time dividends are deposited.
    // A holder's claimable dividends = (balance * magnifiedDividendPerShare
    //   + dividendCorrections[holder]) / MAGNITUDE - withdrawnDividends[holder]
    //
    // dividendCorrections corrects for balance changes mid-stream:
    //   on credit:  corrections -= magnifiedDividendPerShare * amount
    //   on debit:   corrections += magnifiedDividendPerShare * amount
    uint256 private constant MAGNITUDE = 2**128;
    uint256 private _magnifiedDividendPerShare;

    mapping(address => int256)  private _dividendCorrections;
    mapping(address => uint256) private _withdrawnDividends;

    uint256 public totalDividendsDistributed;

    // ─── Events ───────────────────────────────────────────────────────────────
    event Transfer(address indexed from, address indexed to, uint256 value);
    event Approval(address indexed owner, address indexed spender, uint256 value);
    event OwnershipTransferred(address indexed previousOwner, address indexed newOwner);
    event DividendsDistributed(address indexed from, uint256 amount);
    event DividendClaimed(address indexed holder, uint256 amount);

    // ─── Modifiers ────────────────────────────────────────────────────────────
    modifier onlyOwner() {
        require(msg.sender == owner, "EverGrowDividends: caller is not the owner");
        _;
    }

    // ─── Constructor ──────────────────────────────────────────────────────────
    constructor(
        string  memory _name,
        string  memory _symbol,
        uint256 _initialSupply,
        uint256 _dividendTax,
        uint256 _buybackTax,
        uint256 _marketingTax,
        address _marketingWallet,
        address _developmentWallet,
        address _founderWallet,
        address _taxWallet,
        address _reserveWallet
    ) {
        require(
            _dividendTax + _buybackTax + _marketingTax <= 2500,
            "EverGrowDividends: total tax exceeds 25%"
        );
        require(_initialSupply > 0, "EverGrowDividends: supply must be > 0");

        name              = _name;
        symbol            = _symbol;
        owner             = msg.sender;
        dividendTax       = _dividendTax;
        buybackTax        = _buybackTax;
        marketingTax      = _marketingTax;
        marketingWallet   = (_marketingWallet   != address(0)) ? _marketingWallet   : msg.sender;
        developmentWallet = (_developmentWallet != address(0)) ? _developmentWallet : msg.sender;
        founderWallet     = (_founderWallet     != address(0)) ? _founderWallet     : msg.sender;
        taxWallet         = (_taxWallet         != address(0)) ? _taxWallet         : msg.sender;
        reserveWallet     = (_reserveWallet     != address(0)) ? _reserveWallet     : msg.sender;

        _totalSupply = _initialSupply;

        // Initial allocation: 5% development, 3% founder, 2% reserve
        // Remaining 90% to deployer.
        uint256 devAlloc     = (_initialSupply * 5)  / 100;
        uint256 founderAlloc = (_initialSupply * 3)  / 100;
        uint256 reserveAlloc = (_initialSupply * 2)  / 100;
        uint256 deployerAmt  = _initialSupply - devAlloc - founderAlloc - reserveAlloc;

        _mint(msg.sender,         deployerAmt);
        _mint(developmentWallet,  devAlloc);
        _mint(founderWallet,      founderAlloc);
        _mint(reserveWallet,      reserveAlloc);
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
        require(_allowances[sender][msg.sender] >= amount, "EverGrowDividends: transfer amount exceeds allowance");
        _approve(sender, msg.sender, _allowances[sender][msg.sender] - amount);
        return true;
    }

    // ─── Dividend mechanics ───────────────────────────────────────────────────
    // How many tokens this holder can claim right now.
    function withdrawableDividendOf(address holder) public view returns (uint256) {
        uint256 accumulated = uint256(
            int256(_magnifiedDividendPerShare * _balances[holder]) + _dividendCorrections[holder]
        ) / MAGNITUDE;
        return accumulated > _withdrawnDividends[holder]
            ? accumulated - _withdrawnDividends[holder]
            : 0;
    }

    // Total dividends ever accrued to this holder (claimed + unclaimed).
    function accumulativeDividendOf(address holder) public view returns (uint256) {
        return uint256(
            int256(_magnifiedDividendPerShare * _balances[holder]) + _dividendCorrections[holder]
        ) / MAGNITUDE;
    }

    // Claim all pending dividends.
    function claimDividends() external {
        uint256 claimable = withdrawableDividendOf(msg.sender);
        require(claimable > 0, "EverGrowDividends: nothing to claim");
        _withdrawnDividends[msg.sender] += claimable;

        // Mint claimable tokens from the dividend pool.
        _dividendCorrections[msg.sender] -= int256(_magnifiedDividendPerShare * claimable);
        _balances[msg.sender]  += claimable;
        _totalSupply           += claimable;
        emit Transfer(address(this), msg.sender, claimable);
        emit DividendClaimed(msg.sender, claimable);
    }

    // ─── Mint / Burn (owner only) ─────────────────────────────────────────────
    function mint(address to, uint256 amount) external onlyOwner {
        _mint(to, amount);
    }

    function burn(address from, uint256 amount) external onlyOwner {
        require(_balances[from] >= amount, "EverGrowDividends: burn exceeds balance");
        _dividendCorrections[from] += int256(_magnifiedDividendPerShare * amount);
        _balances[from] -= amount;
        _totalSupply    -= amount;
        emit Transfer(from, address(0), amount);
    }

    // ─── Owner admin ──────────────────────────────────────────────────────────
    function transferOwnership(address newOwner) external onlyOwner {
        require(newOwner != address(0), "EverGrowDividends: new owner is zero address");
        emit OwnershipTransferred(owner, newOwner);
        owner = newOwner;
    }

    function setTaxes(uint256 _dividendTax, uint256 _buybackTax, uint256 _marketingTax) external onlyOwner {
        require(_dividendTax + _buybackTax + _marketingTax <= 2500, "EverGrowDividends: total tax exceeds 25%");
        dividendTax  = _dividendTax;
        buybackTax   = _buybackTax;
        marketingTax = _marketingTax;
    }

    function setWallets(
        address _marketingWallet,
        address _developmentWallet,
        address _founderWallet,
        address _taxWallet,
        address _reserveWallet
    ) external onlyOwner {
        require(_marketingWallet != address(0), "EverGrowDividends: zero address");
        marketingWallet   = _marketingWallet;
        developmentWallet = _developmentWallet;
        founderWallet     = _founderWallet;
        taxWallet         = _taxWallet;
        reserveWallet     = _reserveWallet;
    }

    // ─── Internal ─────────────────────────────────────────────────────────────
    function _mint(address to, uint256 amount) private {
        require(to != address(0), "EverGrowDividends: mint to zero address");
        _dividendCorrections[to] -= int256(_magnifiedDividendPerShare * amount);
        _balances[to] += amount;
        emit Transfer(address(0), to, amount);
    }

    function _approve(address _owner, address spender, uint256 amount) private {
        require(_owner  != address(0), "EverGrowDividends: approve from zero address");
        require(spender != address(0), "EverGrowDividends: approve to zero address");
        _allowances[_owner][spender] = amount;
        emit Approval(_owner, spender, amount);
    }

    function _transfer(address from, address to, uint256 amount) private {
        require(from != address(0), "EverGrowDividends: transfer from zero address");
        require(to   != address(0), "EverGrowDividends: transfer to zero address");
        require(amount > 0,         "EverGrowDividends: amount must be > 0");
        require(_balances[from] >= amount, "EverGrowDividends: transfer exceeds balance");

        uint256 tDividend  = (amount * dividendTax)  / 10000;
        uint256 tBuyback   = (amount * buybackTax)   / 10000;
        uint256 tMarketing = (amount * marketingTax) / 10000;
        uint256 tTransfer  = amount - tDividend - tBuyback - tMarketing;

        // ── Update dividend corrections for balance shifts ──────────────────
        _dividendCorrections[from] += int256(_magnifiedDividendPerShare * amount);
        _dividendCorrections[to]   -= int256(_magnifiedDividendPerShare * tTransfer);

        _balances[from] -= amount;
        _balances[to]   += tTransfer;
        emit Transfer(from, to, tTransfer);

        // ── Distribute dividend portion to all current holders ──────────────
        if (tDividend > 0 && _totalSupply > 0) {
            _magnifiedDividendPerShare += (tDividend * MAGNITUDE) / _totalSupply;
            totalDividendsDistributed  += tDividend;
            emit DividendsDistributed(from, tDividend);
        }

        // ── Buyback → taxWallet ─────────────────────────────────────────────
        if (tBuyback > 0) {
            _dividendCorrections[taxWallet] -= int256(_magnifiedDividendPerShare * tBuyback);
            _balances[taxWallet] += tBuyback;
            emit Transfer(from, taxWallet, tBuyback);
        }

        // ── Marketing → marketingWallet ─────────────────────────────────────
        if (tMarketing > 0) {
            _dividendCorrections[marketingWallet] -= int256(_magnifiedDividendPerShare * tMarketing);
            _balances[marketingWallet] += tMarketing;
            emit Transfer(from, marketingWallet, tMarketing);
        }
    }
}
