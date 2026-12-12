// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

/**
 * @title BasicERC20
 * @dev ERC20 token with configurable reflection tax and marketing tax.
 *      Uses the RFI (reflect.finance) pattern for automatic holder rewards.
 *      Reflection tax is redistributed proportionally to all included holders
 *      on every transfer. Marketing tax is sent to the marketing wallet.
 *      Owner can mint new tokens and burn tokens from any address.
 *
 * Constructor args (as sent by deployment-manager.js prepareConstructorArgs):
 *   name          - token name string
 *   symbol        - token symbol string
 *   totalSupply   - total supply already in wei (18 decimals), e.g. 1e24 = 1 million tokens
 *   reflectionTax - basis points, e.g. 150 = 1.5%  (ethers.parseUnits("1.5", 2))
 *   marketingTax  - basis points, e.g. 100 = 1.0%  (ethers.parseUnits("1.0", 2))
 *   marketingWallet - EVM address; falls back to deployer if zero address
 */
contract BasicERC20 {

    // ─── ERC20 metadata ──────────────────────────────────────────────────────
    string  public name;
    string  public symbol;
    uint8   public constant decimals = 18;

    // ─── Ownership ────────────────────────────────────────────────────────────
    address public owner;

    // ─── Tax config (basis points: 10 000 = 100%) ────────────────────────────
    uint256 public reflectionTax;
    uint256 public marketingTax;
    address public marketingWallet;

    // ─── RFI internals ───────────────────────────────────────────────────────
    // Every token has a "t-space" value (the amount users see) and an
    // "r-space" value (stored internally). As reflections accumulate the
    // r/t rate increases so every holder's t-balance grows automatically.
    uint256 private constant _MAX    = type(uint256).max;
    uint256 private _tTotal;          // total supply in t-space
    uint256 private _rTotal;          // total supply in r-space
    uint256 private _tFeeTotal;       // cumulative reflection fees collected

    mapping(address => uint256) private _rOwned;   // r-space balances (all included holders)
    mapping(address => uint256) private _tOwned;   // t-space balances (excluded holders only)
    mapping(address => bool)    private _isExcluded;
    address[] private _excluded;

    mapping(address => mapping(address => uint256)) private _allowances;

    // ─── Events ───────────────────────────────────────────────────────────────
    event Transfer(address indexed from, address indexed to, uint256 value);
    event Approval(address indexed owner, address indexed spender, uint256 value);
    event OwnershipTransferred(address indexed previousOwner, address indexed newOwner);

    // ─── Modifiers ────────────────────────────────────────────────────────────
    modifier onlyOwner() {
        require(msg.sender == owner, "BasicERC20: caller is not the owner");
        _;
    }

    // ─── Constructor ─────────────────────────────────────────────────────────
    constructor(
        string  memory _name,
        string  memory _symbol,
        uint256 _initialSupply,
        uint256 _reflectionTax,
        uint256 _marketingTax,
        address _marketingWallet
    ) {
        require(_reflectionTax + _marketingTax <= 2500, "BasicERC20: total tax exceeds 25%");
        require(_initialSupply > 0, "BasicERC20: supply must be > 0");

        name           = _name;
        symbol         = _symbol;
        owner          = msg.sender;
        reflectionTax  = _reflectionTax;
        marketingTax   = _marketingTax;
        marketingWallet = (_marketingWallet != address(0)) ? _marketingWallet : msg.sender;

        _tTotal = _initialSupply;                     // already in wei from JS
        _rTotal = (_MAX - (_MAX % _tTotal));

        _rOwned[msg.sender] = _rTotal;
        emit Transfer(address(0), msg.sender, _tTotal);
    }

    // ─── ERC20 view functions ─────────────────────────────────────────────────
    function totalSupply() public view returns (uint256) {
        return _tTotal;
    }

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
        require(_allowances[sender][msg.sender] >= amount, "BasicERC20: transfer amount exceeds allowance");
        _approve(sender, msg.sender, _allowances[sender][msg.sender] - amount);
        return true;
    }

    // ─── Mint / Burn (owner only) ─────────────────────────────────────────────
    function mint(address to, uint256 tAmount) external onlyOwner {
        require(to != address(0), "BasicERC20: mint to zero address");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[to]  += rAmount;
        _tTotal      += tAmount;
        _rTotal      += rAmount;
        emit Transfer(address(0), to, tAmount);
    }

    function burn(address from, uint256 tAmount) external onlyOwner {
        require(balanceOf(from) >= tAmount, "BasicERC20: burn exceeds balance");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[from] -= rAmount;
        _tTotal       -= tAmount;
        _rTotal       -= rAmount;
        emit Transfer(from, address(0), tAmount);
    }

    // ─── Owner admin ──────────────────────────────────────────────────────────
    function transferOwnership(address newOwner) external onlyOwner {
        require(newOwner != address(0), "BasicERC20: new owner is zero address");
        emit OwnershipTransferred(owner, newOwner);
        owner = newOwner;
    }

    function setMarketingWallet(address wallet) external onlyOwner {
        require(wallet != address(0), "BasicERC20: zero address");
        marketingWallet = wallet;
    }

    function setTaxes(uint256 _reflectionTax, uint256 _marketingTax) external onlyOwner {
        require(_reflectionTax + _marketingTax <= 2500, "BasicERC20: total tax exceeds 25%");
        reflectionTax = _reflectionTax;
        marketingTax  = _marketingTax;
    }

    // Exclude an address from receiving reflection rewards (e.g. DEX pair, contract)
    function excludeFromReward(address account) external onlyOwner {
        require(!_isExcluded[account], "BasicERC20: already excluded");
        if (_rOwned[account] > 0) {
            _tOwned[account] = _tokenFromReflection(_rOwned[account]);
        }
        _isExcluded[account] = true;
        _excluded.push(account);
    }

    // ─── Reflection helpers ───────────────────────────────────────────────────
    function totalFees() external view returns (uint256) {
        return _tFeeTotal;
    }

    function reflectionFromToken(uint256 tAmount) external view returns (uint256) {
        require(tAmount <= _tTotal, "BasicERC20: amount > supply");
        return tAmount * _getRate();
    }

    function tokenFromReflection(uint256 rAmount) external view returns (uint256) {
        return _tokenFromReflection(rAmount);
    }

    // ─── Internal ─────────────────────────────────────────────────────────────
    function _approve(address _owner, address spender, uint256 amount) private {
        require(_owner  != address(0), "BasicERC20: approve from zero address");
        require(spender != address(0), "BasicERC20: approve to zero address");
        _allowances[_owner][spender] = amount;
        emit Approval(_owner, spender, amount);
    }

    function _transfer(address from, address to, uint256 tAmount) private {
        require(from != address(0), "BasicERC20: transfer from zero address");
        require(to   != address(0), "BasicERC20: transfer to zero address");
        require(tAmount > 0,        "BasicERC20: transfer amount must be > 0");
        require(balanceOf(from) >= tAmount, "BasicERC20: transfer exceeds balance");

        // Compute fee amounts in t-space
        uint256 tReflect  = (tAmount * reflectionTax) / 10000;
        uint256 tMarketing = (tAmount * marketingTax)  / 10000;
        uint256 tTransfer  = tAmount - tReflect - tMarketing;

        uint256 rate = _getRate();
        uint256 rAmount    = tAmount    * rate;
        uint256 rReflect   = tReflect   * rate;
        uint256 rMarketing = tMarketing * rate;
        uint256 rTransfer  = tTransfer  * rate;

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

        // Distribute reflection (reduce rTotal → increases the rate → all holders gain)
        _rTotal     -= rReflect;
        _tFeeTotal  += tReflect;

        // Forward marketing fee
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
        require(rAmount <= _rTotal, "BasicERC20: amount > rTotal");
        return rAmount / _getRate();
    }
}
