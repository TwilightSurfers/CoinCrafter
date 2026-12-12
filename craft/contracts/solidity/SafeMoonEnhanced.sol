// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

/**
 * @title SafeMoonEnhanced
 * @dev Premium reflection token featuring reflection, liquidity, burn, and
 *      marketing taxes. Liquidity tax accumulates in the contract; the owner
 *      can withdraw accumulated liquidity funds at any time.
 *
 * Constructor args (as sent by deployment-manager.js prepareConstructorArgs):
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
contract SafeMoonEnhanced {

    // ─── ERC20 metadata ──────────────────────────────────────────────────────
    string  public name;
    string  public symbol;
    uint8   public constant decimals = 18;

    // ─── Ownership ────────────────────────────────────────────────────────────
    address public owner;

    // ─── Tax config (basis points: 10 000 = 100%) ────────────────────────────
    uint256 public reflectionTax;
    uint256 public liquidityTax;
    uint256 public burnTax;
    uint256 public marketingTax;
    address public marketingWallet;
    address public liquidityWallet;

    // ─── Liquidity accumulator ────────────────────────────────────────────────
    // Liquidity tax tokens accumulate here (in t-space) and can be withdrawn
    // by the owner to add liquidity manually on a DEX.
    uint256 public liquidityAccumulated;

    // ─── RFI internals ───────────────────────────────────────────────────────
    uint256 private constant _MAX   = type(uint256).max;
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
    event LiquidityWithdrawn(address indexed to, uint256 amount);

    // ─── Modifiers ────────────────────────────────────────────────────────────
    modifier onlyOwner() {
        require(msg.sender == owner, "SafeMoonEnhanced: caller is not the owner");
        _;
    }

    // ─── Constructor ──────────────────────────────────────────────────────────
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
        require(
            _reflectionTax + _liquidityTax + _burnTax + _marketingTax <= 2500,
            "SafeMoonEnhanced: total tax exceeds 25%"
        );
        require(_initialSupply > 0, "SafeMoonEnhanced: supply must be > 0");

        name             = _name;
        symbol           = _symbol;
        owner            = msg.sender;
        reflectionTax    = _reflectionTax;
        liquidityTax     = _liquidityTax;
        burnTax          = _burnTax;
        marketingTax     = _marketingTax;
        marketingWallet  = (_marketingWallet != address(0)) ? _marketingWallet : msg.sender;
        liquidityWallet  = (_liquidityWallet  != address(0)) ? _liquidityWallet  : msg.sender;

        _tTotal = _initialSupply;
        _rTotal = (_MAX - (_MAX % _tTotal));
        _rOwned[msg.sender] = _rTotal;
        emit Transfer(address(0), msg.sender, _tTotal);
    }

    // ─── ERC20 view functions ─────────────────────────────────────────────────
    function totalSupply() public view returns (uint256) { return _tTotal; }

    function balanceOf(address account) public view returns (uint256) {
        if (_isExcluded[account]) return _tOwned[account];
        return _tokenFromReflection(_rOwned[account]);
    }

    function allowance(address _owner, address spender) public view returns (uint256) {
        return _allowances[_owner][spender];
    }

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
        require(_allowances[sender][msg.sender] >= amount, "SafeMoonEnhanced: transfer amount exceeds allowance");
        _approve(sender, msg.sender, _allowances[sender][msg.sender] - amount);
        return true;
    }

    // ─── Liquidity withdrawal (owner only) ───────────────────────────────────
    // Owner calls this to send accumulated liquidity tax tokens to liquidityWallet
    // for manual DEX liquidity addition.
    function withdrawLiquidity() external onlyOwner {
        uint256 amount = liquidityAccumulated;
        require(amount > 0, "SafeMoonEnhanced: nothing to withdraw");
        liquidityAccumulated = 0;

        uint256 rAmount = amount * _getRate();
        if (_isExcluded[address(this)]) {
            _tOwned[address(this)] -= amount;
            _rOwned[address(this)] -= rAmount;
        } else {
            _rOwned[address(this)] -= rAmount;
        }
        if (_isExcluded[liquidityWallet]) {
            _tOwned[liquidityWallet] += amount;
            _rOwned[liquidityWallet] += rAmount;
        } else {
            _rOwned[liquidityWallet] += rAmount;
        }
        emit Transfer(address(this), liquidityWallet, amount);
        emit LiquidityWithdrawn(liquidityWallet, amount);
    }

    // ─── Mint / Burn (owner only) ─────────────────────────────────────────────
    function mint(address to, uint256 tAmount) external onlyOwner {
        require(to != address(0), "SafeMoonEnhanced: mint to zero address");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[to] += rAmount;
        _tTotal     += tAmount;
        _rTotal     += rAmount;
        emit Transfer(address(0), to, tAmount);
    }

    function burn(address from, uint256 tAmount) external onlyOwner {
        require(balanceOf(from) >= tAmount, "SafeMoonEnhanced: burn exceeds balance");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[from] -= rAmount;
        _tTotal       -= tAmount;
        _rTotal       -= rAmount;
        emit Transfer(from, address(0), tAmount);
    }

    // ─── Owner admin ──────────────────────────────────────────────────────────
    function transferOwnership(address newOwner) external onlyOwner {
        require(newOwner != address(0), "SafeMoonEnhanced: new owner is zero address");
        emit OwnershipTransferred(owner, newOwner);
        owner = newOwner;
    }

    function setWallets(address _marketingWallet, address _liquidityWallet) external onlyOwner {
        require(_marketingWallet != address(0) && _liquidityWallet != address(0), "SafeMoonEnhanced: zero address");
        marketingWallet = _marketingWallet;
        liquidityWallet = _liquidityWallet;
    }

    function setTaxes(uint256 _reflectionTax, uint256 _liquidityTax, uint256 _burnTax, uint256 _marketingTax) external onlyOwner {
        require(_reflectionTax + _liquidityTax + _burnTax + _marketingTax <= 2500, "SafeMoonEnhanced: total tax exceeds 25%");
        reflectionTax = _reflectionTax;
        liquidityTax  = _liquidityTax;
        burnTax       = _burnTax;
        marketingTax  = _marketingTax;
    }

    function excludeFromReward(address account) external onlyOwner {
        require(!_isExcluded[account], "SafeMoonEnhanced: already excluded");
        if (_rOwned[account] > 0) _tOwned[account] = _tokenFromReflection(_rOwned[account]);
        _isExcluded[account] = true;
        _excluded.push(account);
    }

    // ─── Reflection helpers ───────────────────────────────────────────────────
    function totalFees() external view returns (uint256) { return _tFeeTotal; }

    // ─── Internal ─────────────────────────────────────────────────────────────
    function _approve(address _owner, address spender, uint256 amount) private {
        require(_owner  != address(0), "SafeMoonEnhanced: approve from zero address");
        require(spender != address(0), "SafeMoonEnhanced: approve to zero address");
        _allowances[_owner][spender] = amount;
        emit Approval(_owner, spender, amount);
    }

    function _transfer(address from, address to, uint256 tAmount) private {
        require(from != address(0), "SafeMoonEnhanced: transfer from zero address");
        require(to   != address(0), "SafeMoonEnhanced: transfer to zero address");
        require(tAmount > 0,        "SafeMoonEnhanced: amount must be > 0");
        require(balanceOf(from) >= tAmount, "SafeMoonEnhanced: transfer exceeds balance");

        uint256 tReflect   = (tAmount * reflectionTax) / 10000;
        uint256 tLiquidity = (tAmount * liquidityTax)  / 10000;
        uint256 tBurn      = (tAmount * burnTax)       / 10000;
        uint256 tMarketing = (tAmount * marketingTax)  / 10000;
        uint256 tTransfer  = tAmount - tReflect - tLiquidity - tBurn - tMarketing;

        uint256 rate       = _getRate();
        uint256 rAmount    = tAmount    * rate;
        uint256 rReflect   = tReflect   * rate;
        uint256 rLiquidity = tLiquidity * rate;
        uint256 rBurn      = tBurn      * rate;
        uint256 rMarketing = tMarketing * rate;
        uint256 rTransfer  = tTransfer  * rate;

        // Deduct sender
        if (_isExcluded[from]) { _tOwned[from] -= tAmount; _rOwned[from] -= rAmount; }
        else                   { _rOwned[from] -= rAmount; }

        // Credit recipient
        if (_isExcluded[to]) { _tOwned[to] += tTransfer; _rOwned[to] += rTransfer; }
        else                 { _rOwned[to] += rTransfer; }

        // Reflection: shrink rTotal so all holders' t-balances grow
        _rTotal    -= rReflect;
        _tFeeTotal += tReflect;

        // Liquidity: accumulate in contract address
        if (tLiquidity > 0) {
            liquidityAccumulated += tLiquidity;
            if (_isExcluded[address(this)]) {
                _tOwned[address(this)] += tLiquidity;
                _rOwned[address(this)] += rLiquidity;
            } else {
                _rOwned[address(this)] += rLiquidity;
            }
            emit Transfer(from, address(this), tLiquidity);
        }

        // Burn: reduce supply permanently
        if (tBurn > 0) {
            _tTotal -= tBurn;
            _rTotal -= rBurn;
            emit Transfer(from, address(0), tBurn);
        }

        // Marketing
        if (tMarketing > 0) {
            if (_isExcluded[marketingWallet]) {
                _tOwned[marketingWallet] += tMarketing;
                _rOwned[marketingWallet] += rMarketing;
            } else {
                _rOwned[marketingWallet] += rMarketing;
            }
            emit Transfer(from, marketingWallet, tMarketing);
        }

        emit Transfer(from, to, tTransfer);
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
        require(rAmount <= _rTotal, "SafeMoonEnhanced: amount > rTotal");
        return rAmount / _getRate();
    }
}
