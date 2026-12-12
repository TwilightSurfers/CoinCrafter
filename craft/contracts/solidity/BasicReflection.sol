// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

/**
 * @title BasicReflection
 * @dev Enhanced reflection token used for BASIC_REFLECTION_BASIC and ADVANCED_REFLECTION tiers.
 *      Features:
 *        - Reflection tax  : auto-distributed to all holders (RFI pattern)
 *        - Liquidity tax   : collected in contract; owner can add liquidity manually
 *        - Burn tax        : permanently removed from supply on every transfer
 *        - Marketing tax   : forwarded to marketing wallet
 *        - Optional wallets: marketing wallet and liquidity wallet (fall back to owner)
 *        - Deflationary    : burn tax reduces total supply over time
 *        - Owner mint/burn capability
 *
 * Constructor args (as sent by prepareConstructorArgs in deployment-manager.js):
 *   name             - token name
 *   symbol           - token symbol
 *   totalSupply      - total supply in wei (18 decimals)
 *   reflectionTax    - basis points (e.g. 150 = 1.5%)
 *   liquidityTax     - basis points (e.g. 200 = 2.0%)
 *   burnTax          - basis points (e.g. 100 = 1.0%)
 *   marketingTax     - basis points (e.g. 100 = 1.0%)
 *   marketingWallet  - address (or zero → deployer)
 *   liquidityWallet  - address (or zero → deployer)
 */
contract BasicReflection {

    // ─── ERC20 metadata ──────────────────────────────────────────────────────
    string  public name;
    string  public symbol;
    uint8   public constant decimals = 18;

    // ─── Ownership ────────────────────────────────────────────────────────────
    address public owner;

    // ─── Tax config (basis points) ────────────────────────────────────────────
    uint256 public reflectionTax;
    uint256 public liquidityTax;
    uint256 public burnTax;
    uint256 public marketingTax;
    address public marketingWallet;
    address public liquidityWallet;

    // ─── Liquidity accumulator ────────────────────────────────────────────────
    uint256 public pendingLiquidity;   // t-space tokens waiting to be added to a DEX

    // ─── RFI internals ───────────────────────────────────────────────────────
    uint256 private constant _MAX = type(uint256).max;
    uint256 private _tTotal;
    uint256 private _rTotal;
    uint256 private _tFeeTotal;

    mapping(address => uint256) private _rOwned;
    mapping(address => uint256) private _tOwned;
    mapping(address => bool)    private _isExcluded;
    address[] private _excluded;

    mapping(address => mapping(address => uint256)) private _allowances;

    // ─── Events ───────────────────────────────────────────────────────────────
    event Transfer(address indexed from, address indexed to, uint256 value);
    event Approval(address indexed owner, address indexed spender, uint256 value);
    event OwnershipTransferred(address indexed previousOwner, address indexed newOwner);
    event LiquidityAccumulated(uint256 tAmount);
    event TokensBurned(address indexed from, uint256 tAmount);

    modifier onlyOwner() {
        require(msg.sender == owner, "BasicReflection: caller is not the owner");
        _;
    }

    // ─── Constructor ─────────────────────────────────────────────────────────
    constructor(
        string  memory _name,
        string  memory _symbol,
        uint256 _initialSupply,
        uint256 _reflectionTax,
        uint256 _liquidityTax,
        uint256 _burnTax,
        uint256 _marketingTax,
        address _marketingWallet,
        address _liquidityWallet
    ) {
        uint256 totalTax = _reflectionTax + _liquidityTax + _burnTax + _marketingTax;
        require(totalTax <= 2500, "BasicReflection: total tax exceeds 25%");
        require(_initialSupply > 0, "BasicReflection: supply must be > 0");

        name             = _name;
        symbol           = _symbol;
        owner            = msg.sender;
        reflectionTax    = _reflectionTax;
        liquidityTax     = _liquidityTax;
        burnTax          = _burnTax;
        marketingTax     = _marketingTax;
        marketingWallet  = (_marketingWallet  != address(0)) ? _marketingWallet  : msg.sender;
        liquidityWallet  = (_liquidityWallet  != address(0)) ? _liquidityWallet  : msg.sender;

        _tTotal = _initialSupply;
        _rTotal = (_MAX - (_MAX % _tTotal));

        _rOwned[msg.sender] = _rTotal;
        emit Transfer(address(0), msg.sender, _tTotal);
    }

    // ─── ERC20 view ───────────────────────────────────────────────────────────
    function totalSupply() public view returns (uint256) { return _tTotal; }

    function balanceOf(address account) public view returns (uint256) {
        if (_isExcluded[account]) return _tOwned[account];
        return _tokenFromReflection(_rOwned[account]);
    }

    function allowance(address _owner, address spender) public view returns (uint256) {
        return _allowances[_owner][spender];
    }

    // ─── ERC20 write ──────────────────────────────────────────────────────────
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
        require(_allowances[sender][msg.sender] >= amount, "BasicReflection: allowance exceeded");
        _approve(sender, msg.sender, _allowances[sender][msg.sender] - amount);
        return true;
    }

    // ─── Mint / Burn ──────────────────────────────────────────────────────────
    function mint(address to, uint256 tAmount) external onlyOwner {
        require(to != address(0), "BasicReflection: mint to zero address");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[to] += rAmount;
        _tTotal     += tAmount;
        _rTotal     += rAmount;
        emit Transfer(address(0), to, tAmount);
    }

    function burn(address from, uint256 tAmount) external onlyOwner {
        require(balanceOf(from) >= tAmount, "BasicReflection: burn exceeds balance");
        _burnTokens(from, tAmount);
    }

    // ─── Owner admin ──────────────────────────────────────────────────────────
    function transferOwnership(address newOwner) external onlyOwner {
        require(newOwner != address(0), "BasicReflection: zero address");
        emit OwnershipTransferred(owner, newOwner);
        owner = newOwner;
    }

    function setWallets(address _marketingWallet, address _liquidityWallet) external onlyOwner {
        if (_marketingWallet != address(0)) marketingWallet = _marketingWallet;
        if (_liquidityWallet != address(0)) liquidityWallet = _liquidityWallet;
    }

    function setTaxes(
        uint256 _reflectionTax,
        uint256 _liquidityTax,
        uint256 _burnTax,
        uint256 _marketingTax
    ) external onlyOwner {
        require(_reflectionTax + _liquidityTax + _burnTax + _marketingTax <= 2500,
                "BasicReflection: total tax exceeds 25%");
        reflectionTax = _reflectionTax;
        liquidityTax  = _liquidityTax;
        burnTax       = _burnTax;
        marketingTax  = _marketingTax;
    }

    // Transfer accumulated liquidity tokens to the liquidity wallet
    function withdrawLiquidity() external onlyOwner {
        require(pendingLiquidity > 0, "BasicReflection: no pending liquidity");
        uint256 amount = pendingLiquidity;
        pendingLiquidity = 0;
        _creditAddress(liquidityWallet, amount);
        emit Transfer(address(this), liquidityWallet, amount);
    }

    function excludeFromReward(address account) external onlyOwner {
        require(!_isExcluded[account], "BasicReflection: already excluded");
        if (_rOwned[account] > 0) {
            _tOwned[account] = _tokenFromReflection(_rOwned[account]);
        }
        _isExcluded[account] = true;
        _excluded.push(account);
    }

    // ─── Reflection info ─────────────────────────────────────────────────────
    function totalFees() external view returns (uint256) { return _tFeeTotal; }

    // ─── Internal ─────────────────────────────────────────────────────────────
    function _approve(address _owner, address spender, uint256 amount) private {
        require(_owner  != address(0), "BasicReflection: approve from zero");
        require(spender != address(0), "BasicReflection: approve to zero");
        _allowances[_owner][spender] = amount;
        emit Approval(_owner, spender, amount);
    }

    function _transfer(address from, address to, uint256 tAmount) private {
        require(from != address(0), "BasicReflection: transfer from zero");
        require(to   != address(0), "BasicReflection: transfer to zero");
        require(tAmount > 0,        "BasicReflection: amount must be > 0");
        require(balanceOf(from) >= tAmount, "BasicReflection: exceeds balance");

        // Compute t-space fees
        uint256 tReflect   = (tAmount * reflectionTax) / 10000;
        uint256 tLiquidity = (tAmount * liquidityTax)  / 10000;
        uint256 tBurn      = (tAmount * burnTax)       / 10000;
        uint256 tMarketing = (tAmount * marketingTax)  / 10000;
        uint256 tTransfer  = tAmount - tReflect - tLiquidity - tBurn - tMarketing;

        uint256 rate      = _getRate();
        uint256 rAmount   = tAmount   * rate;
        uint256 rReflect  = tReflect  * rate;
        uint256 rTransfer = tTransfer * rate;

        // Deduct from sender
        if (_isExcluded[from]) {
            _tOwned[from] -= tAmount;
            _rOwned[from] -= rAmount;
        } else {
            _rOwned[from] -= rAmount;
        }

        // Credit recipient
        if (_isExcluded[to]) {
            _tOwned[to] += tTransfer;
            _rOwned[to] += rTransfer;
        } else {
            _rOwned[to] += rTransfer;
        }

        // Reflection: shrink rTotal → rate rises → all holders gain proportionally
        _rTotal    -= rReflect;
        _tFeeTotal += tReflect;

        // Liquidity: accumulate in contract for owner to add later
        if (tLiquidity > 0) {
            pendingLiquidity += tLiquidity;
            emit LiquidityAccumulated(tLiquidity);
        }

        // Deflationary burn: reduce both supplies
        if (tBurn > 0) {
            _burnFromSupply(tBurn, rate);
        }

        // Marketing fee
        if (tMarketing > 0) {
            _creditAddress(marketingWallet, tMarketing);
            emit Transfer(from, marketingWallet, tMarketing);
        }

        emit Transfer(from, to, tTransfer);
    }

    // Burn tokens from supply (called during transfer, reduces _tTotal)
    function _burnFromSupply(uint256 tBurn, uint256 rate) private {
        uint256 rBurn = tBurn * rate;
        _tTotal -= tBurn;
        _rTotal -= rBurn;
        emit TokensBurned(address(0), tBurn);
    }

    // External burn (owner initiated) — just remove from holder, reduce supply
    function _burnTokens(address from, uint256 tAmount) private {
        uint256 rAmount = tAmount * _getRate();
        if (_isExcluded[from]) {
            _tOwned[from] -= tAmount;
            _rOwned[from] -= rAmount;
        } else {
            _rOwned[from] -= rAmount;
        }
        _tTotal -= tAmount;
        _rTotal -= rAmount;
        emit Transfer(from, address(0), tAmount);
    }

    function _creditAddress(address account, uint256 tAmount) private {
        uint256 rAmount = tAmount * _getRate();
        if (_isExcluded[account]) {
            _tOwned[account] += tAmount;
            _rOwned[account] += rAmount;
        } else {
            _rOwned[account] += rAmount;
        }
    }

    function _getRate() private view returns (uint256) {
        (uint256 rSupply, uint256 tSupply) = _getCurrentSupply();
        return rSupply / tSupply;
    }

    function _getCurrentSupply() private view returns (uint256, uint256) {
        uint256 rSupply = _rTotal;
        uint256 tSupply = _tTotal;
        for (uint256 i = 0; i < _excluded.length; i++) {
            if (_rOwned[_excluded[i]] > rSupply || _tOwned[_excluded[i]] > tSupply)
                return (_rTotal, _tTotal);
            rSupply -= _rOwned[_excluded[i]];
            tSupply -= _tOwned[_excluded[i]];
        }
        if (rSupply < _rTotal / _tTotal) return (_rTotal, _tTotal);
        return (rSupply, tSupply);
    }

    function _tokenFromReflection(uint256 rAmount) private view returns (uint256) {
        require(rAmount <= _rTotal, "BasicReflection: amount > rTotal");
        return rAmount / _getRate();
    }
}
