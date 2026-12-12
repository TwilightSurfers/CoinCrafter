// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

/**
 * @title ERC20Pausable
 * @dev ERC20 token with reflection tax, marketing tax, and owner-controlled
 *      pause/unpause. Uses the RFI (reflect.finance) pattern for automatic
 *      holder rewards. When paused, all transfers revert until unpaused.
 *
 * Constructor args (as sent by deployment-manager.js prepareConstructorArgs):
 *   name            - token name string
 *   symbol          - token symbol string
 *   totalSupply     - total supply in wei (18 decimals)
 *   reflectionTax   - basis points, e.g. 150 = 1.5%
 *   marketingTax    - basis points, e.g. 100 = 1.0%
 *   marketingWallet - EVM address; falls back to deployer if zero address
 */
contract ERC20Pausable {

    // ─── ERC20 metadata ──────────────────────────────────────────────────────
    string  public name;
    string  public symbol;
    uint8   public constant decimals = 18;

    // ─── Ownership ────────────────────────────────────────────────────────────
    address public owner;

    // ─── Pause state ──────────────────────────────────────────────────────────
    bool public paused;

    // ─── Tax config (basis points: 10 000 = 100%) ────────────────────────────
    uint256 public reflectionTax;
    uint256 public marketingTax;
    address public marketingWallet;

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
    event Paused(address account);
    event Unpaused(address account);

    // ─── Modifiers ────────────────────────────────────────────────────────────
    modifier onlyOwner() {
        require(msg.sender == owner, "ERC20Pausable: caller is not the owner");
        _;
    }

    modifier whenNotPaused() {
        require(!paused, "ERC20Pausable: transfers are paused");
        _;
    }

    // ─── Constructor ──────────────────────────────────────────────────────────
    constructor(
        string  memory _name,
        string  memory _symbol,
        uint256 _initialSupply,
        uint256 _reflectionTax,
        uint256 _marketingTax,
        address _marketingWallet
    ) {
        require(_reflectionTax + _marketingTax <= 2500, "ERC20Pausable: total tax exceeds 25%");
        require(_initialSupply > 0, "ERC20Pausable: supply must be > 0");

        name            = _name;
        symbol          = _symbol;
        owner           = msg.sender;
        reflectionTax   = _reflectionTax;
        marketingTax    = _marketingTax;
        marketingWallet = (_marketingWallet != address(0)) ? _marketingWallet : msg.sender;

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

    function transfer(address recipient, uint256 amount) public whenNotPaused returns (bool) {
        _transfer(msg.sender, recipient, amount);
        return true;
    }

    function transferFrom(address sender, address recipient, uint256 amount) public whenNotPaused returns (bool) {
        _transfer(sender, recipient, amount);
        require(_allowances[sender][msg.sender] >= amount, "ERC20Pausable: transfer amount exceeds allowance");
        _approve(sender, msg.sender, _allowances[sender][msg.sender] - amount);
        return true;
    }

    // ─── Pause control (owner only) ───────────────────────────────────────────
    function pause() external onlyOwner {
        require(!paused, "ERC20Pausable: already paused");
        paused = true;
        emit Paused(msg.sender);
    }

    function unpause() external onlyOwner {
        require(paused, "ERC20Pausable: not paused");
        paused = false;
        emit Unpaused(msg.sender);
    }

    // ─── Mint / Burn (owner only) ─────────────────────────────────────────────
    function mint(address to, uint256 tAmount) external onlyOwner {
        require(to != address(0), "ERC20Pausable: mint to zero address");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[to] += rAmount;
        _tTotal     += tAmount;
        _rTotal     += rAmount;
        emit Transfer(address(0), to, tAmount);
    }

    function burn(address from, uint256 tAmount) external onlyOwner {
        require(balanceOf(from) >= tAmount, "ERC20Pausable: burn exceeds balance");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[from] -= rAmount;
        _tTotal       -= tAmount;
        _rTotal       -= rAmount;
        emit Transfer(from, address(0), tAmount);
    }

    // ─── Owner admin ──────────────────────────────────────────────────────────
    function transferOwnership(address newOwner) external onlyOwner {
        require(newOwner != address(0), "ERC20Pausable: new owner is zero address");
        emit OwnershipTransferred(owner, newOwner);
        owner = newOwner;
    }

    function setMarketingWallet(address wallet) external onlyOwner {
        require(wallet != address(0), "ERC20Pausable: zero address");
        marketingWallet = wallet;
    }

    function setTaxes(uint256 _reflectionTax, uint256 _marketingTax) external onlyOwner {
        require(_reflectionTax + _marketingTax <= 2500, "ERC20Pausable: total tax exceeds 25%");
        reflectionTax = _reflectionTax;
        marketingTax  = _marketingTax;
    }

    function excludeFromReward(address account) external onlyOwner {
        require(!_isExcluded[account], "ERC20Pausable: already excluded");
        if (_rOwned[account] > 0) {
            _tOwned[account] = _tokenFromReflection(_rOwned[account]);
        }
        _isExcluded[account] = true;
        _excluded.push(account);
    }

    // ─── Reflection helpers ───────────────────────────────────────────────────
    function totalFees() external view returns (uint256) { return _tFeeTotal; }

    function reflectionFromToken(uint256 tAmount) external view returns (uint256) {
        require(tAmount <= _tTotal, "ERC20Pausable: amount > supply");
        return tAmount * _getRate();
    }

    function tokenFromReflection(uint256 rAmount) external view returns (uint256) {
        return _tokenFromReflection(rAmount);
    }

    // ─── Internal ─────────────────────────────────────────────────────────────
    function _approve(address _owner, address spender, uint256 amount) private {
        require(_owner  != address(0), "ERC20Pausable: approve from zero address");
        require(spender != address(0), "ERC20Pausable: approve to zero address");
        _allowances[_owner][spender] = amount;
        emit Approval(_owner, spender, amount);
    }

    function _transfer(address from, address to, uint256 tAmount) private {
        require(from != address(0), "ERC20Pausable: transfer from zero address");
        require(to   != address(0), "ERC20Pausable: transfer to zero address");
        require(tAmount > 0,        "ERC20Pausable: amount must be > 0");
        require(balanceOf(from) >= tAmount, "ERC20Pausable: transfer exceeds balance");

        uint256 tReflect   = (tAmount * reflectionTax) / 10000;
        uint256 tMarketing = (tAmount * marketingTax)  / 10000;
        uint256 tTransfer  = tAmount - tReflect - tMarketing;

        uint256 rate       = _getRate();
        uint256 rAmount    = tAmount    * rate;
        uint256 rReflect   = tReflect   * rate;
        uint256 rMarketing = tMarketing * rate;
        uint256 rTransfer  = tTransfer  * rate;

        if (_isExcluded[from]) { _tOwned[from] -= tAmount; _rOwned[from] -= rAmount; }
        else                   { _rOwned[from] -= rAmount; }

        if (_isExcluded[to]) { _tOwned[to] += tTransfer; _rOwned[to] += rTransfer; }
        else                 { _rOwned[to] += rTransfer; }

        _rTotal    -= rReflect;
        _tFeeTotal += tReflect;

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
        require(rAmount <= _rTotal, "ERC20Pausable: amount > rTotal");
        return rAmount / _getRate();
    }
}
